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
        $relatedBookId = $appointment->related_book_id ?? null;

        // The authoritative business rule (confirmed directly): remaining = max(0, rawRequiredAmount -
        // localPaidTotal - dynamicsPaidAmount - discount); usedBalanceApplied = min(totalUsedBalance,
        // remaining). Both $localPaidTotal (local 'paid' payments, an app-level concept) and
        // $paidAmountForBody (DY365's own, independent PaidAmount field — does NOT represent the local
        // payments) are real, separate amounts already settled, and both reduce what's left for used_balance
        // to cover; neither is folded into the other or excluded. Always compared against
        // $rawRequiredAmount — a previous version of this method separately reduced a $required variable by
        // the full used_balance via a feature-flag-gated calculation that never knew about discount at all,
        // then compared $remainingAfterDiscount against that inconsistent value instead — two numbers that
        // disagreed whenever discount and a sizeable used_balance were both involved, confirmed as a
        // genuine, real production mismatch (not a rounding issue).
        $rawRequiredAmount = (float) ($appointmentData['required_amount'] ?? 0);
        $paidAmountForBody = (float) ($appointmentData['PaidAmount'] ?? 0);
        $totalUsedBalance = abs((float) ($appointmentData['used_balance'] ?? 0));
        $localPaidTotal = (float) $appointment->payments()->where('status', 'paid')->sum('price');

        // Discount, UsedBalance, and PaidAmount sent to DY365 below must sum to EXACTLY DY365's own
        // rawRequiredAmount — never TotalAmountSum, and never the raw, uncapped local discount column.
        // Confirmed directly, with a live, concrete counter-example: DY365 DOES count UsedBalance normally
        // when rawRequiredAmount is still genuinely positive (required=500, discount=200, PaidAmount=100,
        // UsedBalance=200 → sums to 500, accepted). But once rawRequiredAmount reaches 0 — DY365 has
        // already, internally decided the wallet alone covers everything, before this call ever happens —
        // it does not expect or accept an additional UsedBalance claim on top of that: a request sending
        // the full, uncapped local discount (200) with UsedBalance computed against TotalAmountSum (259)
        // was rejected with DY365's own "Amount mismatch" (its required_amount=0, calculated_amount=200 —
        // Discount+PaidAmount alone, UsedBalance silently never counted at all in that case). Capping
        // $discountValue at $rawRequiredAmount here — before it's used for usedBalanceApplied, for
        // remainingAfterDiscount, and for the 'Discount' field in the body below — keeps all three
        // consistent with what DY365 itself expects to receive.
        $discountValue = min((float) ($appointment->discount ?? 0), $rawRequiredAmount);

        // Only the part of DY365's PaidAmount this appointment actually needs is applied (and sent back to
        // DY365 as PaidAmount); anything beyond the required amount is overpaid — see PaidAmountApplication.
        $paidApplication = \App\Services\Payment\PaidAmountApplication::compute(
            $rawRequiredAmount,
            $discountValue,
            $localPaidTotal,
            $paidAmountForBody,
            $totalUsedBalance
        );
        $appliedPaidAmount = $paidApplication['applied_paid_amount'];
        $overpaidAmount = $paidApplication['overpaid_amount'];
        $usedBalanceApplied = $paidApplication['used_balance_applied'];

        // localPaidTotal and paidAmountForBody subtracted here directly, not just relied on indirectly
        // through usedBalanceApplied's own internal calculation — usedBalanceApplied only correctly
        // "absorbs" them when totalUsedBalance is large enough to fully cover what's left after them; when
        // it is (the common case), leaving them out here still produced a confirmed, genuine production
        // false rejection: required=1099, discount=95.56, localPaidTotal=0.01, paidAmountForBody=0,
        // usedBalanceApplied=1003.43 (fully covering everything) still left a stray 0.01 unaccounted for in
        // this formula alone, which (plus floating-point noise) exceeded the 0.01 threshold and triggered
        // no_paid_payments on a genuinely fully-settled appointment.
        $remainingAfterDiscount = max(0, $rawRequiredAmount - $discountValue - $localPaidTotal - $appliedPaidAmount - $usedBalanceApplied);

        // Saved regardless of whether this call ends up actually completing the appointment — these two
        // values describe what DY365's own data looks like right now (the full balance available, and how
        // much of it this appointment's own discount+required_amount would actually consume), not whether
        // the send succeeded.
        $appointment->total_used_balance = $totalUsedBalance;
        $appointment->used_balance_applied = $usedBalanceApplied;
        $appointment->applied_paid_amount = $appliedPaidAmount;
        $appointment->overpaid_amount = $overpaidAmount;
        $appointment->save();

        if ($overpaidAmount > 0) {
            Log::warning('Appointment overpaid: only the applied part of PaidAmount is sent to DY365', [
                'appointment_id' => $appointment->id,
                'book_id' => $appointment->book_id,
                'required_amount' => $rawRequiredAmount,
                'dy_paid_amount' => $paidAmountForBody,
                'local_paid' => $localPaidTotal,
                'applied_paid_amount' => $appliedPaidAmount,
                'overpaid_amount' => $overpaidAmount,
            ]);
        }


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
        // PaidAmount sent here is only the APPLIED part of DY365's own PaidAmount (any excess is overpaid_amount). UsedBalance is $usedBalanceApplied computed above
        // — the amount ACTUALLY consumed (localPaidTotal and DY365's own PaidAmount subtracted first,
        // alongside discount, then only as much of the remaining balance as still needed), never the raw
        // available balance DY365 reported.
        $body = [
            '_contract' => array_merge([
                'worker'            => $appointment->tech_id ?? null,
                'SalesOrderId'      => $appointment->sales_order_id,
                'BookId'            => $appointment->book_id,
                'Discount'          => $discountValue,
                'PaidAmount'        => $appliedPaidAmount,
                'UsedBalance'       => $usedBalanceApplied ?? 0,
                'SalesLines'        => $salesLines,
                'InstalltionStatus' => $installmentStatus,
                'relatedBookId'     => $relatedBookId,
            ], $serialPayload),
        ];

        if (!empty($extraBody)) {
            $body = array_replace_recursive($body, $extraBody);
            $body['_contract']['Discount'] = $discountValue;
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

        // ✅ Same discount-aware adjustment already applied in sendPaymentLinks()'s own
        // copy of this check: total_sum_validation is evaluated against the goods subtotal
        // AFTER discount, not the raw DY365 TotalAmountSum. $appointmentData never carries
        // a Discount field (refSingleAppointmentByBookId() doesn't return one), so this
        // reads the appointment's own local discount column directly — same source
        // sendPaymentLinks() uses (uncapped; this is a threshold check, not the
        // DY365-payload cap used elsewhere in this class for $discountValue).
        // A discount that drops the customer's actual, effective spend below the $500
        // threshold means a delivery fee (fes-transportation) is now required, the same
        // as if the goods had genuinely been priced that low from the start. Discount
        // only ever reduces the subtotal (never below 0), so this cannot turn a
        // genuinely-required fee into an unexpected one — only the other direction.
        $discount = (float) ($appointment->discount ?? 0);
        $totalAmountSumAfterDiscount = max(0, $totalAmountSum - $discount);

        // ✅ Delivery-fee rule — see DeliveryFeeThreshold: the goods subtotal EXCLUDES the
        // delivery-fee line itself (and the tech-visit price), same as the controller-side
        // check in sendPaymentLinks()/completeAppointment(). Comparing the raw
        // TotalAmountSum made goods of 465–499 impossible to satisfy.
        $adjustedTotalAmountSum = \App\Services\Payment\DeliveryFeeThreshold::subtotal($totalAmountSumAfterDiscount, $salesLines);
        $deliveryFeeViolation   = \App\Services\Payment\DeliveryFeeThreshold::violation($totalAmountSumAfterDiscount, $salesLines);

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
                    'discount' => $discount,
                    'total_amount_sum_after_discount' => $totalAmountSumAfterDiscount,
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
                    'discount' => $discount,
                    'total_amount_sum_after_discount' => $totalAmountSumAfterDiscount,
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

        // Same reasoning as dispatch()'s own $remainingAfterDiscount/$usedBalanceApplied — kept in sync for
        // the same reason the rest of this method already is (the authoritative business rule: remaining =
        // max(0, rawRequiredAmount - localPaidTotal - dynamicsPaidAmount - discount); usedBalanceApplied =
        // min(totalUsedBalance, remaining) — see dispatch()'s own docblock for the full reasoning). Always
        // compared against $rawRequiredAmount, never a separately flag-reduced value. Read-only here, same
        // as the rest of preCheck(): computed for the decisions below, never persisted (no markers written,
        // no command fired — this method only predicts dispatch()'s outcome, it never performs it).
        $rawRequiredAmount = (float) ($appointmentData['required_amount'] ?? 0);
        $paidAmountForBody = (float) ($appointmentData['PaidAmount'] ?? 0);
        $totalUsedBalance = abs((float) ($appointmentData['used_balance'] ?? 0));
        $localPaidTotal = (float) $appointment->payments()->where('status', 'paid')->sum('price');

        // Same reasoning as dispatch()'s own $discountValue cap — kept in sync for the same reason the rest
        // of this method already is: Discount/UsedBalance/PaidAmount sent to DY365 must sum to EXACTLY
        // rawRequiredAmount, never TotalAmountSum — confirmed live, with a concrete counter-example, that
        // DY365 does not accept an additional UsedBalance claim once its own rawRequiredAmount has already
        // reached 0 (see dispatch()'s own docblock for the full reasoning).
        $discountValue = min((float) ($appointment->discount ?? 0), $rawRequiredAmount);

        // Only the part of DY365's PaidAmount this appointment actually needs is applied (and sent back to
        // DY365 as PaidAmount); anything beyond the required amount is overpaid — see PaidAmountApplication.
        $paidApplication = \App\Services\Payment\PaidAmountApplication::compute(
            $rawRequiredAmount,
            $discountValue,
            $localPaidTotal,
            $paidAmountForBody,
            $totalUsedBalance
        );
        $appliedPaidAmount = $paidApplication['applied_paid_amount'];
        $overpaidAmount = $paidApplication['overpaid_amount'];
        $usedBalanceApplied = $paidApplication['used_balance_applied'];

        $remainingAfterDiscount = max(0, $rawRequiredAmount - $discountValue - $localPaidTotal - $appliedPaidAmount - $usedBalanceApplied);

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
                'Discount'          => $discountValue,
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
