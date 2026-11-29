<?php

namespace App\Services\Payment;

use App\Http\Controllers\Api\NewDirectIntegrationController;
use App\Models\AppointmentTransactionSerial;
use App\Models\DirectAppointment;
use App\Services\CheckCompleteStatus\CheckCompleteService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class PaymentCompletionDispatcher
{
    public function __construct(
        protected CheckCompleteService $checkCompleteService
    ) {}

    public function dispatch(DirectAppointment $appointment, array $extraBody = [])
    {
        // 1) idempotency
        if ((int) ($appointment->complete_flag ?? 0) === 1) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'already_completed'];
        }
        $appointmentData = $this->getAppointmentDataFromDynamics($appointment);
        $required = (float) ($appointmentData['required_amount'] ?? 0);
        $relatedBookId = $appointment->related_book_id ?? null;

        // ✅ New required_amount calculation (Step 4 — same shared
        // calculator/flag as sendPaymentLinks/completeAppointment/
        // checkPaymentStatus). PaidAmount/used_balance are only present
        // when $appointmentData came from the live DY365 response
        // (source === 'dynamics'); the DB-fallback branch has neither
        // key, so they safely default to 0 there — same as
        // required_amount's own existing fallback.
        if (\App\Models\Setting::isActive('new_required_amount_calculation_active')) {
            $paidAmount  = (float) ($appointmentData['PaidAmount'] ?? 0);
            $usedBalance = abs((float) ($appointmentData['used_balance'] ?? 0));

            $required = app(\App\Services\Payment\RequiredAmountCalculator::class)
                ->calculate($required, $paidAmount, $usedBalance);
        }
        // The appointment's own local discount — a 100%-discount appointment (discount covers
        // required_amount entirely, see FullDiscountGuard) has zero real 'paid' payments by design, the
        // same way a genuinely required_amount===0 appointment does — yet $required alone never reflects
        // that, since discount is a local application concept DY365 itself doesn't factor into
        // required_amount/PaidAmount/UsedBalance. Used only for the "is anything still genuinely owed"
        // decisions below (the lock-marker reset and the no_paid_payments/sales_lines_empty fallbacks) —
        // $required itself is left untouched everywhere else (e.g. the DY365 request body below still
        // reports the real, un-discounted required_amount; Discount is reported to DY365 separately).
        //
        // used_balance is also factored in here now — not just discount — using the raw, un-adjusted
        // required_amount/PaidAmount/used_balance DY365 reported (not the possibly already-reduced $required
        // above), so this reflects what's genuinely still owed regardless of whether
        // new_required_amount_calculation_active happens to be on. discount is applied before used_balance
        // (see calculateUsedBalanceApplied()) — e.g. required_amount=30, discount=10, used_balance=30: only
        // 20 of the used_balance is ever considered "applied", not the full 30, so a customer's remaining
        // 10 isn't silently consumed by an appointment that only needed 20 of it.
        $discountValue = (float) ($appointment->discount ?? 0);
        $rawRequiredAmount = (float) ($appointmentData['required_amount'] ?? 0);
        $paidAmountForBody = (float) ($appointmentData['PaidAmount'] ?? 0);
        $totalUsedBalance = abs((float) ($appointmentData['used_balance'] ?? 0));
        // Local 'paid' payments folded in here alongside DY365's own PaidAmount — not just discount — the
        // same gap CheckCompleteService::checkPayments() had: without it, a local payment is effectively
        // counted twice (once directly via SalesLines, once more by leaving usedBalanceApplied too high
        // by that same amount), which overstates what's still owed and makes the DY365 body's own
        // UsedBalance wrong.
        $localPaidTotal = (float) $appointment->payments()->where('status', 'paid')->sum('price');
        $usedBalanceApplied = app(RequiredAmountCalculator::class)->calculateUsedBalanceApplied(
            $rawRequiredAmount,
            $paidAmountForBody + $localPaidTotal,
            $totalUsedBalance,
            $discountValue
        );

        $remainingAfterDiscount = max(0, $required - $discountValue - $usedBalanceApplied);

        // Saved regardless of whether this call ends up actually completing the appointment — these two
        // values describe what DY365's own data looks like right now (the full balance available, and how
        // much of it this appointment's own discount+required_amount would actually consume), not whether
        // the send succeeded.
        $appointment->total_used_balance = $totalUsedBalance;
        $appointment->used_balance_applied = $usedBalanceApplied;
        $appointment->save();


        $serialPayload = $this->buildSalesLinesSerial($appointmentData);

        // ✅ Read directly from the appointment record — the caller is
        // expected to have already saved installment_status onto
        // $appointment before calling dispatch(), so this always reflects
        // whatever was actually persisted, rather than requiring every
        // caller to also pass it separately as an extra argument.
        $installmentStatus = $appointment->installment_status;

        // Same InstallmentStatus/fes-tech-visit/fes-transportation rules as
        // SendPaymentLinksRequest / NewCompleteAppointmentRequest, checked
        // here against the appointment's real sales lines (not payment
        // lines) instead of client-submitted items.
        $validation = $this->validateInstallmentStatusItems($appointment, $appointmentData);
        if ($validation !== null) {
            return $validation;
        }

        // ✅ Stock validation — was previously ONLY enforced upstream in
        // sendPaymentLinks()/completeAppointment() (via
        // salesLinesSummaryByBookId()), meaning any other caller of
        // dispatch()/preCheck() (a retry job, an admin action, etc.) had
        // zero stock enforcement of its own. Now checked here directly,
        // so this service is self-contained rather than trusting callers
        // to have already validated it.
        $stockValidation = $this->validateStockAvailability($appointment, $appointmentData);
        if ($stockValidation !== null) {
            return $stockValidation;
        }

        // ✅ naqi-s00004 exclusivity — unconditional, applies regardless
        // of order_type or InstallmentStatus.
        $itemExclusivityValidation = $this->validateItemExclusivity($appointmentData);
        if ($itemExclusivityValidation !== null) {
            return $itemExclusivityValidation;
        }

        // ✅ Cooldown — same rule as sendPaymentLinks()/completeAppointment():
        // don't proceed until 15 minutes have passed since the
        // technician's previous appointment, unless the most recent one
        // IS this same appointment.
        $cooldownRemaining = app(NewDirectIntegrationController::class)
            ->getRemainingCooldownMinutes($appointment->tech_id, $appointment->book_id);

        if (!(is_null($cooldownRemaining) || $cooldownRemaining === 0)) {
            return [
                'ok'     => false,
                'reason' => 'cooldown_active',
                'detail' => 'Please wait before sending another appointment to Dynamics.',
                'timer'  => $cooldownRemaining,
            ];
        }

        // 2) lock marker (with stale running unlock)
        $marker = (string) ($appointment->complete_v2_calling ?? '');

        // ✅ لو required=0 وعايز تعيد الإرسال: reset markers تلقائيًا
        // (ده يحقق طلبك "زي completeAppointment")
        if (abs($remainingAfterDiscount) < 0.01) {
            if (
                str_contains($marker, 'running:')
                || str_contains($marker, 'blocked:')
                || str_contains($marker, 'failed:')
                || str_contains($marker, 'exception:')
                || str_contains($marker, 'stopped:')
            ) {
                $appointment->update([
                    'complete_v2_calling' => null,
                    'complete_flag'       => 0,
                ]);
                $marker = '';
            }
        } else {
            // نفس منطق stale running للـ paid
            if (str_starts_with($marker, 'running:')) {
                $ts = trim(str_replace('running:', '', $marker));
                try {
                    $started = Carbon::parse($ts);
                    if ($started->diffInMinutes(now()) > 1) {
                        Log::warning('Stale running lock detected. Allowing retry.', [
                            'appointment_id' => $appointment->id,
                            'marker' => $marker,
                        ]);
                        $marker = '';
                    }
                } catch (\Throwable $e) {
                    $marker = '';
                }
            }
        }

        $alreadyTriggered =
            str_contains($marker, 'running:')
            || str_contains($marker, 'done:')
            || str_contains($marker, 'failed:')
            || str_contains($marker, 'exception:')
            || str_contains($marker, 'blocked:')
            || str_contains($marker, 'stopped:');

        if ($alreadyTriggered) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'already_triggered', 'marker' => $marker];
        }

        // 3) build salesLines
        $payments = $appointment->payments()
            ->where('status', 'paid')
            ->orderBy('id')
            ->get()
            ->unique(fn($p) => ($p->payment_type ?? 'unknown') . '_' . ($p->reference_id ?? $p->id))
            ->values();

        if ($payments->isEmpty()) {
            if (abs($remainingAfterDiscount) < 0.01) {
                // ✅ required=0 => allow with dummy salesLines
                $salesLines = [
                    [
                        'TotalAmount'      => 0.0,   // لو validator بيرفض 0 خليها 0.01
                        'PaymentReference' => null,
                        'PaymentMethod'    => 'CASH',
                    ],
                ];
            } else {
                return ['ok' => false, 'reason' => 'no_paid_payments'];
            }
        } else {
            $salesLines = $payments->map(function ($p) {
                $method = strtoupper((string) ($p->payment_type ?? ''));

                if ($method === 'TABBY') $method = 'TABI';
                if ($method === 'TABI')  $method = 'TABI';
                if ($method === 'TAMARA') $method = 'TAMARA';
                if ($method === 'E-COMMERCE' || $method === 'ECOMMERCE') $method = 'E-Commerce';
                if ($method === 'ALINMAPAY') $method = 'AL-InmaPay';

                return [
                    'TotalAmount'      => (float) ($p->price ?? 0),
                    'PaymentReference' => $p->payment_id ?: ($p->reference_id ?: null),
                    'PaymentMethod'    => $method,
                ];
            })->toArray();
        }

        // 4) build body
        //
        // PaidAmount / UsedBalance here are informational payload fields for DY365 — computed fresh from
        // $appointmentData regardless of whether the new_required_amount_calculation_active flag is on,
        // since they're just reporting what happened, not changing $required itself. UsedBalance
        // specifically reflects the amount ACTUALLY consumed (discount applied first, then only as much of
        // the balance as still needed — see $usedBalanceApplied above), not the raw available balance DY365
        // reported.
        $body = [
            '_contract' => array_merge([
                'worker'            => $appointment->tech_id ?? null,
                'SalesOrderId'      => $appointment->sales_order_id,
                'BookId'            => $appointment->book_id,
                'Discount'          => (float) ($appointment->discount ?? 0),
                'PaidAmount'        => $paidAmountForBody,
                'UsedBalance'       => $usedBalanceApplied ?? 0,
                'SalesLines'        => $salesLines,
                'InstalltionStatus' => $installmentStatus,
                'relatedBookId'     => $relatedBookId,
            ], $serialPayload),
        ];

        if (!empty($extraBody)) {
            $body = array_replace_recursive($body, $extraBody);
            $body['_contract']['Discount'] = (float) ($appointment->discount ?? 0);
        }



        // 5) pre-check
        $check = $this->checkCompleteService->checkPayments($appointment->book_id, $body);

        // ✅ لو السبب sales_lines_empty ومع required=0: اعمل fallback lines وحاول تاني
        if (!(($check['ok'] ?? false) === true)) {
            if (abs($remainingAfterDiscount) < 0.01 && ($check['reason'] ?? null) === 'sales_lines_empty') {
                $body['_contract']['salesLines'] = [
                    [
                        'TotalAmount'      => 0.0,
                        'PaymentReference' => null,
                        'PaymentMethod'    => 'CASH',
                    ],
                ];
                $check2 = $this->checkCompleteService->checkPayments($appointment->book_id, $body);
                if (($check2['ok'] ?? false) !== true) {
                    $appointment->update([
                        'complete_v2_calling' => 'blocked:' . now()->format('Y-m-d H:i:s'),
                    ]);
                    return ['ok' => false, 'reason' => $check2['reason'] ?? 'blocked', 'check' => $check2];
                }
            } else {
                $appointment->update([
                    'complete_v2_calling' => 'blocked:' . now()->format('Y-m-d H:i:s'),
                ]);
                return ['ok' => false, 'reason' => $check['reason'] ?? 'blocked', 'check' => $check];
            }
        }

        // 6) exec
        $appointment->update([
            'complete_v2_calling' => 'running:' . now()->format('Y-m-d H:i:s'),
        ]);

        $appointment->update([
            'total_amount_sum'   => (float) ($appointmentData['TotalAmountSum'] ?? 0),
            'dy_required_amount' => $rawRequiredAmount,
            'used_balance'       => abs((float) ($appointmentData['used_balance'] ?? 0)),
            'paid_amount'        => $paidAmountForBody,
        ]);

        $payloadJson = json_encode($body, JSON_UNESCAPED_UNICODE);
        $payloadB64  = base64_encode($payloadJson);

        // Previously a raw background shell command (php artisan ... &). That's unobservable and
        // fragile in a way that matches exactly what was seen in production: complete_v2_calling stuck at
        // "running:" forever with dy_body/dy_response still null — meaning payments:complete never
        // actually ran, or died before reaching its own dy_body write. A detached shell process leaves no
        // trace if it fails to spawn at all (a disabled exec() in a hardened PHP-FPM pool is a common way
        // for this to silently no-op), if the webserver's process group gets recycled before it fully
        // detaches, or for any number of other reasons a bare `&` shell job can vanish without a trace.
        // Artisan::queue() dispatches through Laravel's own queue (config/queue.php hardcodes the
        // 'database' driver here) instead of a shell subprocess — same fire-and-forget behavior (this
        // method still returns immediately; a queue worker processes it separately), but failures land in
        // the failed_jobs table where they're visible, and the job the same code already runs elsewhere
        // (SyncTechnicianStockJob, fixed the same way) confirms a worker is actually running against this
        // queue connection.
        \Illuminate\Support\Facades\Artisan::queue('payments:complete', [
            'appointmentId' => (string) $appointment->id,
            'bodyB64'       => $payloadB64,
        ]);

        // Evaluation is NOT sent from here anymore — this only queues payments:complete, it does not wait
        // for or confirm that job's own Dynamics sync actually succeeds. Sending here meant every caller of
        // this method (storeAttachments, the complete-form submission, the dashboard's manual
        // "send-completion", Tamara's delayed retry) could trigger a standalone evaluation before Dynamics
        // sync was even attempted, let alone confirmed. The evaluation send now lives in
        // CompleteSuccessPaymentsCommand (the payments:complete command itself), specifically in the branch
        // where DY365's completeSuccessPaymentsV2 response actually confirms Status === true — the one
        // place this is genuinely known to have succeeded.
        return ['ok' => true, 'dispatched' => true];
    }

    protected function getAppointmentDataFromDynamics(DirectAppointment $appointment): array
    {
        try {
            $controller = app(NewDirectIntegrationController::class);
            $singleAppointment = $controller->refSingleAppointmentByBookId($appointment->book_id);

            if ($singleAppointment instanceof \Illuminate\Http\JsonResponse) {
                $singleAppointment = $singleAppointment->getData(true);
            }

            if (
                empty($singleAppointment) ||
                !is_array($singleAppointment)
            ) {


                return [
                    'book_id'         => $appointment->book_id,
                    'sales_order_id'  => $appointment->sales_order_id,
                    'required_amount' => (float) ($appointment->required_amount ?? 0),
                    'sales_lines'     => [],
                    'source'          => 'db_fallback',
                ];
            }

            return $singleAppointment + [
                'source' => 'dynamics',
            ];
        } catch (\Throwable $e) {


            return [
                'book_id'         => $appointment->book_id,
                'sales_order_id'  => $appointment->sales_order_id,
                'required_amount' => (float) ($appointment->required_amount ?? 0),

                'sales_lines'     => [],
                'source'          => 'db_fallback',
            ];
        }
    }

    /**
     * Same InstallmentStatus/fes-tech-visit/fes-transportation rule set as
     * SendPaymentLinksRequest / NewCompleteAppointmentRequest, checked
     * against the appointment's real sales_lines. Shared between
     * dispatch() and preCheck() so they can never drift apart.
     *
     * Returns null when valid, or the ['ok' => false, ...] array to
     * return immediately when invalid.
     */
    protected function validateInstallmentStatusItems(DirectAppointment $appointment, array $appointmentData): ?array
    {
        $installmentStatus = $appointment->installment_status;
        $orderType = $appointmentData['OrderTypeId'] ?? $appointment->order_type;

        // Widened from تركيب-only: the delivery-fee/TotalAmountSum rule
        // below also applies to منتجات, so both types need to reach this
        // method now. The InstallmentStatus-specific sub-checks further
        // below remain scoped to تركيب only, since InstallmentStatus is
        // only ever populated for that order type.
        if (!in_array($orderType, ['تركيب', 'منتجات'], true)) {
            return null;
        }

        $salesLines = $appointmentData['sales_lines'] ?? [];

        $hasFesTechVisit = collect($salesLines)->contains(
            fn($line) => strtolower(trim($line['ItemNumber'] ?? '')) === 'fes-tech-visit'
        );
        $hasDlvFee1 = collect($salesLines)->contains(
            fn($line) => strtolower(trim($line['ItemNumber'] ?? '')) === 'fes-transportation'
        );

        if ($installmentStatus === 'Need_installation') {
            $isValidSingleVisitLine =
                count($salesLines) === 1 &&
                strtolower(trim($salesLines[0]['ItemNumber'] ?? '')) === 'fes-tech-visit';

            if (!$isValidSingleVisitLine) {
                return [
                    'ok'     => false,
                    'reason' => 'installment_status_item_mismatch',
                    'detail' => 'When InstallmentStatus is Need_installation, sales lines must contain exactly one item with ItemNumber = fes-tech-visit, and it cannot be combined with any other products.',
                ];
            }
        } elseif ($installmentStatus === 'Completed') {
            if ($hasFesTechVisit) {
                return [
                    'ok'     => false,
                    'reason' => 'installment_status_item_mismatch',
                    'detail' => 'When InstallmentStatus is Completed, sales lines must not contain ItemNumber = fes-tech-visit.',
                ];
            }
        }

        if ($hasFesTechVisit && $hasDlvFee1) {
            return [
                'ok'     => false,
                'reason' => 'fes_tech_visit_dlv_fee1_conflict',
                'detail' => 'ItemNumber = fes-tech-visit and ItemNumber = fes-transportation cannot both be present on the same appointment.',
            ];
        }

        // Same TotalAmountSum/fes-transportation rule as SendPaymentLinksRequest /
        // NewCompleteAppointmentRequest's controller-level check:
        //   - goods subtotal < 500 (and not tech-visit-only) → sales_lines
        //     MUST include fes-transportation (or naqi-s00004).
        //   - goods subtotal >= 500 → sales_lines must NOT include fes-transportation.
        // "Goods subtotal" = TotalAmountSum without the delivery-fee line itself.
        $totalAmountSum = (float) ($appointmentData['TotalAmountSum'] ?? 0);
        $logService = app(\App\Services\Logs\TechnicianAppointmentLogService::class);

        // ✅ Delivery-fee rule — see DeliveryFeeThreshold: the goods subtotal EXCLUDES the
        // delivery-fee line itself (and the tech-visit price), same as the controller-side
        // check in sendPaymentLinks()/completeAppointment(). Comparing the raw
        // TotalAmountSum made goods of 465–499 impossible to satisfy.
        $adjustedTotalAmountSum = \App\Services\Payment\DeliveryFeeThreshold::subtotal($totalAmountSum, $salesLines);
        $deliveryFeeViolation   = \App\Services\Payment\DeliveryFeeThreshold::violation($totalAmountSum, $salesLines);

        if ($deliveryFeeViolation === \App\Services\Payment\DeliveryFeeThreshold::MISSING) {
            $logService->validationFailed(
                techId: $appointment->tech_id,
                action: 'payment_completion_dispatch',
                bookId: $appointment->book_id,
                salesOrderId: $appointment->sales_order_id,
                message: 'Missing required delivery fee line for low-value تركيب/منتجات appointment',
                responsePayload: [
                    'order_type_id'    => $orderType,
                    'total_amount_sum' => $totalAmountSum,
                    'adjusted_total_amount_sum' => $adjustedTotalAmountSum,
                ],
            );

            return [
                'ok'     => false,
                'reason' => 'total_sum_validation_lower_than_500_missing_delivery_fee',
                'detail' => 'total_sum_validation_lower_than_500_missing_delivery_fee(fes-transportation)',
            ];
        } elseif ($deliveryFeeViolation === \App\Services\Payment\DeliveryFeeThreshold::UNEXPECTED) {
            $logService->validationFailed(
                techId: $appointment->tech_id,
                action: 'payment_completion_dispatch',
                bookId: $appointment->book_id,
                salesOrderId: $appointment->sales_order_id,
                message: 'Unexpected delivery fee line for a تركيب/منتجات appointment that does not qualify for it',
                responsePayload: [
                    'order_type_id'    => $orderType,
                    'total_amount_sum' => $totalAmountSum,
                    'adjusted_total_amount_sum' => $adjustedTotalAmountSum,
                ],
            );

            return [
                'ok'     => false,
                'reason' => 'total_sum_validation_500_or_more_unexpected_delivery_fee',
                'detail' => 'total_sum_validation_500_or_more_unexpected_delivery_fee(fes-transportation)',
            ];
        }

        return null;
    }

    /**
     * Stock validation — same logic as
     * NewDirectIntegrationController::salesLinesSummaryByBookId(), reused
     * via buildStockMapForSalesLines() rather than duplicated, but sourced
     * from the technician's own record (getTechnicianUser($appointment->tech_id))
     * instead of Auth::user(), since this service can run outside an
     * authenticated HTTP request (a queued job, an admin action, etc.).
     *
     * Filters out service-type lines (OrderTypeId === 'خدمات') the same
     * way the controller version does, then flags any remaining line
     * where the technician's warehouse has zero or insufficient quantity
     * for what the appointment requires.
     *
     * Returns null when valid, or ['ok' => false, ...] to return
     * immediately when stock is insufficient — same convention as
     * validateInstallmentStatusItems().
     */
    protected function validateStockAvailability(DirectAppointment $appointment, array $appointmentData): ?array
    {
        $salesLines = $appointmentData['sales_lines'] ?? [];

        if (empty($salesLines)) {
            // Nothing to check — the free-appointment / db_fallback paths
            // already handle an empty sales_lines case elsewhere.
            return null;
        }

        $technicianUser = app(NewDirectIntegrationController::class)
            ->getTechnicianUser((string) $appointment->tech_id);

        if (!$technicianUser || empty($technicianUser->warehouse_id)) {
            Log::warning('Stock validation skipped — technician or warehouse_id not found.', [
                'appointment_id' => $appointment->id,
                'tech_id'        => $appointment->tech_id,
            ]);

            return null; // can't validate without a warehouse — don't block on missing data
        }

        $nonServiceLines = array_values(array_filter($salesLines, function ($line) {
            return ($line['OrderTypeId'] ?? null) !== 'خدمات';
        }));

        if (empty($nonServiceLines)) {
            return null; // all lines are services — nothing physical to check stock for
        }

        $stockMap = app(NewDirectIntegrationController::class)
            ->buildStockMapForSalesLines($nonServiceLines, $technicianUser->warehouse_id);

        $zeroStockLines = array_values(array_filter(
            array_map(function ($line) use ($stockMap) {
                $itemNumber   = strtolower($line['ItemNumber'] ?? '');
                $maxQuantity  = $stockMap->get($itemNumber)['Quantity'] ?? 0;
                $lineQuantity = $line['Quantity'] ?? 0;

                return [
                    'item_number'  => $line['ItemNumber'] ?? null,
                    'quantity'     => $lineQuantity,
                    'max_quantity' => $maxQuantity,
                ];
            }, $nonServiceLines),
            fn($line) => $line['max_quantity'] === 0 || $line['max_quantity'] < $line['quantity']
        ));

        if (!empty($zeroStockLines)) {
            return [
                'ok'     => false,
                'reason' => 'insufficient_stock',
                'detail' => $zeroStockLines,
            ];
        }

        return null;
    }

    /**
     * naqi-s00004 must be kept entirely separate — if present, it cannot
     * be combined with any other products, regardless of order_type or
     * InstallmentStatus. Unconditional, unlike validateInstallmentStatusItems()
     * which is gated to تركيب/منتجات only.
     */
    protected function validateItemExclusivity(array $appointmentData): ?array
    {
        $salesLines = collect($appointmentData['sales_lines'] ?? []);

        // naqi-s00004 and fes-transportation must never be the ONLY two
        // items together — if both are present with nothing else, reject.
        // Either alone, or either alongside other items, is fine.
        $hasNaqiS00004 = $salesLines->contains(
            fn($line) => strtolower(trim($line['ItemNumber'] ?? '')) === 'naqi-s00004'
        );
        $hasFesTransportation = $salesLines->contains(
            fn($line) => strtolower(trim($line['ItemNumber'] ?? '')) === 'fes-transportation'
        );

        if ($hasNaqiS00004 && $hasFesTransportation && $salesLines->count() === 2) {
            return [
                'ok'     => false,
                'reason' => 'item_exclusivity_violation',
                'detail' => 'item_exclusivity_validation(naqi-s00004,fes-transportation)',
            ];
        }

        return null;
    }

    /**
     * Validates whether the appointment is eligible for completion dispatch.
     * Runs the same idempotency + lock + pre-check logic as dispatch()
     * but WITHOUT writing any markers or firing the command.
     * Used as a gate before allowing form submission.
     */
    public function preCheck(DirectAppointment $appointment): array
    {
        // ── Already completed ─────────────────────────────────────────────
        if ((int) ($appointment->complete_flag ?? 0) === 1) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'already_completed'];
        }

        // ── Load Dynamics data + required amount ──────────────────────────
        $appointmentData = $this->getAppointmentDataFromDynamics($appointment);
        $required        = (float) ($appointmentData['required_amount'] ?? 0);

        // ✅ Same new calculation as dispatch() — kept in sync since this
        // method exists specifically to predict dispatch()'s outcome.
        if (\App\Models\Setting::isActive('new_required_amount_calculation_active')) {
            $paidAmount  = (float) ($appointmentData['PaidAmount'] ?? 0);
            $usedBalance = abs((float) ($appointmentData['used_balance'] ?? 0));

            $required = app(\App\Services\Payment\RequiredAmountCalculator::class)
                ->calculate($required, $paidAmount, $usedBalance);
        }

        // Same reasoning as dispatch()'s own $remainingAfterDiscount/$usedBalanceApplied — kept in sync for
        // the same reason the rest of this method already is. Read-only here, same as the rest of
        // preCheck(): computed for the decisions below, never persisted (no markers written, no command
        // fired — this method only predicts dispatch()'s outcome, it never performs it).
        $discountValue = (float) ($appointment->discount ?? 0);
        $rawRequiredAmount = (float) ($appointmentData['required_amount'] ?? 0);
        $paidAmountForBody = (float) ($appointmentData['PaidAmount'] ?? 0);
        $totalUsedBalance = abs((float) ($appointmentData['used_balance'] ?? 0));
        // Local 'paid' payments folded in here alongside DY365's own PaidAmount — not just discount — the
        // same gap CheckCompleteService::checkPayments() had: without it, a local payment is effectively
        // counted twice (once directly via SalesLines, once more by leaving usedBalanceApplied too high
        // by that same amount), which overstates what's still owed and makes the DY365 body's own
        // UsedBalance wrong.
        $localPaidTotal = (float) $appointment->payments()->where('status', 'paid')->sum('price');
        $usedBalanceApplied = app(RequiredAmountCalculator::class)->calculateUsedBalanceApplied(
            $rawRequiredAmount,
            $paidAmountForBody + $localPaidTotal,
            $totalUsedBalance,
            $discountValue
        );

        $remainingAfterDiscount = max(0, $required - $discountValue - $usedBalanceApplied);

        $serialPayload   = $this->buildSalesLinesSerial($appointmentData);

        // ✅ Read directly from the appointment record, same as dispatch().
        $installmentStatus = $appointment->installment_status;

        // Same InstallmentStatus/fes-tech-visit/fes-transportation rules as
        // dispatch() — kept in sync via the shared helper since this
        // method exists specifically to predict dispatch()'s outcome
        // before allowing form submission.
        $validation = $this->validateInstallmentStatusItems($appointment, $appointmentData);
        if ($validation !== null) {
            return $validation;
        }

        // Same stock check as dispatch() — kept in sync via the shared helper.
        $stockValidation = $this->validateStockAvailability($appointment, $appointmentData);
        if ($stockValidation !== null) {
            return $stockValidation;
        }

        // Same item-exclusivity check as dispatch().
        $itemExclusivityValidation = $this->validateItemExclusivity($appointmentData);
        if ($itemExclusivityValidation !== null) {
            return $itemExclusivityValidation;
        }

        // Same cooldown check as dispatch() — kept in sync since this
        // method exists specifically to predict dispatch()'s outcome.
        $cooldownRemaining = app(NewDirectIntegrationController::class)
            ->getRemainingCooldownMinutes($appointment->tech_id, $appointment->book_id);

        if (!(is_null($cooldownRemaining) || $cooldownRemaining === 0)) {
            return [
                'ok'     => false,
                'reason' => 'cooldown_active',
                'detail' => 'Please wait before sending another appointment to Dynamics.',
                'timer'  => $cooldownRemaining,
            ];
        }

        // ── Check lock marker ─────────────────────────────────────────────
        $marker = (string) ($appointment->complete_v2_calling ?? '');

        if (abs($remainingAfterDiscount) < 0.01) {
            if (
                str_contains($marker, 'running:')
                || str_contains($marker, 'blocked:')
                || str_contains($marker, 'failed:')
                || str_contains($marker, 'exception:')
                || str_contains($marker, 'stopped:')
            ) {
                $marker = ''; // would be reset on actual dispatch
            }
        } else {
            if (str_starts_with($marker, 'running:')) {
                $ts = trim(str_replace('running:', '', $marker));
                try {
                    $started = Carbon::parse($ts);
                    if ($started->diffInMinutes(now()) > 1) {
                        $marker = '';
                    }
                } catch (\Throwable) {
                    $marker = '';
                }
            }
        }

        $alreadyTriggered =
            str_contains($marker, 'running:')
            || str_contains($marker, 'done:')
            || str_contains($marker, 'failed:')
            || str_contains($marker, 'exception:')
            || str_contains($marker, 'blocked:')
            || str_contains($marker, 'stopped:');

        if ($alreadyTriggered) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'already_triggered', 'marker' => $marker];
        }

        // ── Build payments + salesLines ───────────────────────────────────
        $payments = $appointment->payments()
            ->where('status', 'paid')
            ->orderBy('id')
            ->get()
            ->unique('reference_id')
            ->values();

        if ($payments->isEmpty()) {
            if (abs($remainingAfterDiscount) < 0.01) {
                $salesLines = [[
                    'TotalAmount'      => 0.0,
                    'PaymentReference' => null,
                    'PaymentMethod'    => 'CASH',
                ]];
            } else {
                return ['ok' => false, 'reason' => 'no_paid_payments'];
            }
        } else {
            $salesLines = $payments->map(function ($p) {
                $method = strtoupper((string) ($p->payment_type ?? ''));

                if ($method === 'TABBY')                              $method = 'TABI';
                if ($method === 'TAMARA')                             $method = 'TAMARA';
                if ($method === 'E-COMMERCE' || $method === 'ECOMMERCE') $method = 'E-Commerce';
                if ($method === 'ALINMAPAY')                          $method = 'AL-InmaPay';

                return [
                    'TotalAmount'      => (float) ($p->price ?? 0),
                    'PaymentReference' => $p->payment_id ?: ($p->reference_id ?: null),
                    'PaymentMethod'    => $method,
                ];
            })->toArray();
        }

        // ── Build body ────────────────────────────────────────────────────
        $body = [
            '_contract' => array_merge([
                'worker'            => $appointment->tech_id ?? null,
                'SalesOrderId'      => $appointment->sales_order_id,
                'BookId'            => $appointment->book_id,
                'UsedBalance'       => $usedBalanceApplied,
                'Discount'          => (float) ($appointment->discount ?? 0),
                'SalesLines'        => $salesLines,
                'InstalltionStatus' => $installmentStatus,
            ], $serialPayload),
        ];

        // ── Pre-check only — no markers written, no command fired ─────────
        $check = $this->checkCompleteService->checkPayments($appointment->book_id, $body);

        if (($check['ok'] ?? false) !== true) {
            if (abs($remainingAfterDiscount) < 0.01 && ($check['reason'] ?? null) === 'sales_lines_empty') {
                $body['_contract']['salesLines'] = [[
                    'TotalAmount'      => 0.0,
                    'PaymentReference' => null,
                    'PaymentMethod'    => 'CASH',
                ]];
                $check2 = $this->checkCompleteService->checkPayments($appointment->book_id, $body);

                if (($check2['ok'] ?? false) !== true) {
                    return ['ok' => false, 'reason' => $check2['reason'] ?? 'blocked', 'check' => $check2];
                }
            } else {
                return ['ok' => false, 'reason' => $check['reason'] ?? 'blocked', 'check' => $check];
            }
        }

        return ['ok' => true, 'can_dispatch' => true];
    }
    public function buildSalesLinesSerial(array $appointmentData): array
    {

        $salesLinesSerial = collect($appointmentData['sales_lines'] ?? [])
            ->map(function ($line) {
                $saleslineId = $line['SaleslineId'] ?? null;
                $isSerial    = (bool) ($line['IsSerial'] ?? false);
                $quantity    = (int) ($line['Quantity'] ?? 0);

                if (!$saleslineId) {
                    throw new \RuntimeException('SaleslineId is missing in sales line.');
                }

                if (!$isSerial) {
                    return null;
                }

                $serialNumbers = $this->getSerialNumbersForSalesLineFromDb($saleslineId);

                if (count($serialNumbers) !== $quantity) {
                    throw new \RuntimeException(
                        "SaleslineId {$saleslineId} requires {$quantity} serial numbers, got " . count($serialNumbers)
                    );
                }

                return [
                    'SaleslineId'  => $saleslineId,
                    'SerialNumber' => collect($serialNumbers)->map(fn($serial) => [
                        'Serial' => $serial,
                    ])->toArray(),
                ];
            })
            ->filter() // removes null (non-serial lines)
            ->values()
            ->toArray();

        return [
            'SalesLinesSerial' => $salesLinesSerial,
        ];
    }

    protected function getSerialNumbersForSalesLineFromDb(int|string $saleslineId): array
    {
        return AppointmentTransactionSerial::query()
            ->where('sales_line_rec_id', $saleslineId)
            ->whereNotNull('serial')
            ->pluck('serial')
            ->filter(fn($serial) => !blank($serial))
            ->values()
            ->toArray();
    }
}
