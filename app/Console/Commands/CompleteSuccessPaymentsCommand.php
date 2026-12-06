<?php

namespace App\Console\Commands;

use App\Models\CompleteIssue;
use Illuminate\Console\Command;
use App\Models\DirectAppointment;
use App\Services\DY365\DyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\Payment\TechnicianSendCooldown;
use App\Services\Payment\PaymentCompletionValidator;
use App\Http\Controllers\Api\NewDirectIntegrationController;

class CompleteSuccessPaymentsCommand extends Command
{
    // ✅ changed {body} -> {bodyB64}
    protected $signature = 'payments:complete {appointmentId} {bodyB64}';
    protected $description = 'Complete success payments for a specific appointment from Dynamics system';

    public function handle(): int
    {
        $appointmentId = (int) $this->argument('appointmentId');
        $bodyB64       = (string) $this->argument('bodyB64');

        $appointment = DirectAppointment::find($appointmentId);
        if (!$appointment) {
            $this->error("❌ Appointment with ID {$appointmentId} not found.");
            return Command::FAILURE;
        }

        // ✅ idempotency: already completed
        if ((int) ($appointment->complete_flag ?? 0) === 1) {
            $this->info("✅ Appointment {$appointmentId} already completed. Skipping.");
            return Command::SUCCESS;
        }



        Log::info("🚀 CompleteSuccessPaymentsCommand started", [
            'appointment_id' => $appointmentId,
        ]);

        // ✅ Decode Base64 -> JSON
        $bodyJson = base64_decode($bodyB64, true);
        if ($bodyJson === false) {
            return $this->fail(
                'Invalid base64 body provided',
                $appointment,
                $appointmentId
            );
        }

        // Decode JSON
        $body = json_decode($bodyJson, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->fail(
                'Invalid JSON body provided',
                $appointment,
                $appointmentId
            );
        }

        $validation = PaymentCompletionValidator::validate($body);
        if (!$validation['ok']) {
            return $this->saveIssueAndStop(
                $validation['reason'],
                $appointment,
                $appointmentId,
                $appointment->sales_order_id,
                $appointment->book_id ?? 'unknown',
                $body
            );
        }

        Log::info('Decoded body', ['body' => $body]);

        $contract = $body['_contract'] ?? null;
        if (!$contract) {
            return $this->fail('Missing _contract object', $appointment, $appointmentId, $body);
        }

        $salesOrderId = $contract['SalesOrderId'] ?? null;
        $bookId       = $contract['BookId'] ?? null;

        if (!$bookId) {
            return $this->fail('Missing BookId in contract', $appointment, $appointmentId, $body);
        }

        // ✅ Optional safety: ensure appointment matches payload
        if (!empty($appointment->book_id) && $appointment->book_id !== $bookId) {
            return $this->saveIssueAndStop(
                'BookId mismatch with appointment',
                $appointment,
                $appointmentId,
                $salesOrderId,
                $bookId,
                $body
            );
        }
        if (!empty($appointment->sales_order_id) && $salesOrderId && $appointment->sales_order_id !== $salesOrderId) {
            return $this->saveIssueAndStop(
                'SalesOrderId mismatch with appointment',
                $appointment,
                $appointmentId,
                $salesOrderId,
                $bookId,
                $body
            );
        }

        /**
         * ✅ Normalize SalesLines (accept both cases)
         */
        $salesLines = $contract['SalesLines']
            ?? $contract['salesLines']
            ?? null;

        /**
         * 🚫 HARD STOP — SalesLines validation
         */
        if (!is_array($salesLines) || empty($salesLines)) {
            return $this->saveIssueAndStop(
                'SalesLines is missing or empty',
                $appointment,
                $appointmentId,
                $salesOrderId,
                $bookId,
                $body
            );
        }

        try {
            /**
             * 🟡 Step 1: Reconcile against the immutable snapshot PaymentCompletionDispatcher::dispatch()
             * already built and validated (via CheckCompleteService::checkPayments(), moments before
             * queuing this same command) — never re-derive amounts with a second, independent formula.
             *
             * Confirmed directly (full investigation, "Investigate and propose a targeted fix..."): this
             * command previously re-fetched required_amount fresh via refSingleAppointmentByBookId(), then
             * reduced it through RequiredAmountCalculator::calculate() WITHOUT a $discount argument at all
             * — a different, inconsistent formula from the one dispatch()/preCheck()/checkPayments() all
             * share — while separately comparing that against $totalAmount + $discount, which never
             * accounted for PaidAmount or UsedBalance at all. The two sides of that comparison shared no
             * common inputs, and reproduced the exact live production error even from a single, consistent
             * snapshot (no timing race needed): required=259, PaidAmount=0, used_balance=695, discount=100
             * — calculate(259, 0, 695) alone nets required_amount down to 0, while totalAmount(0, dummy
             * SalesLines) + discount(100) = 100, producing "Amount mismatch" on an appointment dispatch()
             * had already confirmed was fully, correctly settled.
             *
             * The invariant dispatch()/checkPayments() already established and require to be true before
             * ever queuing this command: SalesLines_sum + Discount + PaidAmount + UsedBalance ==
             * dy_required_amount. SalesLines_sum is the same local 'paid' payments total as
             * PaymentCompletionDispatcher's own $localPaidTotal (0.0 for the dummy fallback line);
             * dy_required_amount is the exact rawRequiredAmount dispatch() itself used, persisted the same
             * instant this command was queued — not a fresh, later DY365 fetch, which can both drift out of
             * sync with the body already built (a different live snapshot) and apply a different formula
             * (as it did here) to whatever it fetches.
             */
            $totalAmount = (float) collect($salesLines)->sum(
                fn($line) => (float) ($line['TotalAmount'] ?? 0)
            );

            $discount    = (float) ($contract['Discount'] ?? 0);
            $paidAmount  = (float) ($contract['PaidAmount'] ?? 0);
            $usedBalance = (float) ($contract['UsedBalance'] ?? 0);

            $calculatedAmount = $totalAmount + $discount + $paidAmount + $usedBalance;
            $requiredAmount   = (float) ($appointment->dy_required_amount ?? 0);

            /**
             * 🔵 Step 2: Verification/diagnostic only — logs the LIVE DY365 status, required_amount,
             * PaidAmount, and used_balance, alongside whether new_required_amount_calculation_active is on.
             * Deliberately read-only: nothing here feeds into $calculatedAmount/$requiredAmount above, or
             * into the amount_mismatch decision below — reusing this fresh fetch to ALSO recompute the
             * comparison itself is exactly the bug Step 1 was just fixed to remove (a second, independent
             * formula applied to a second, later DY365 snapshot, disagreeing with the body dispatch() had
             * already built and validated). This exists purely so a live appointment's actual DY365 state at
             * the moment this command runs is visible in the logs, without it ever being able to change the
             * outcome.
             */
            try {
                $liveAppointment = app(NewDirectIntegrationController::class)
                    ->refSingleAppointmentByBookId($bookId);

                if ($liveAppointment instanceof \Illuminate\Http\JsonResponse) {
                    $liveAppointment = $liveAppointment->getData(true);
                }

                Log::info('Live DY365 snapshot at command execution time (diagnostic only)', [
                    'appointment_id' => $appointmentId,
                    'book_id' => $bookId,
                    'live_status' => $liveAppointment['Status'] ?? null,
                    'live_required_amount' => $liveAppointment['required_amount'] ?? null,
                    'live_paid_amount' => $liveAppointment['PaidAmount'] ?? null,
                    'live_used_balance' => $liveAppointment['used_balance'] ?? null,
                    'new_required_amount_calculation_active' => \App\Models\Setting::isActive('new_required_amount_calculation_active'),
                    'snapshot_dy_required_amount' => $requiredAmount,
                    'snapshot_calculated_amount' => $calculatedAmount,
                ]);
            } catch (\Throwable $e) {
                // Never let a diagnostic-only fetch block or alter the actual completion attempt.
                Log::warning('Live DY365 diagnostic fetch failed (non-fatal, does not affect this command)', [
                    'appointment_id' => $appointmentId,
                    'error' => $e->getMessage(),
                ]);
            }

            /**
             * 🟠 Step 3: Amount mismatch
             */
            // Same rule as CheckCompleteService::checkPayments() (whole halalas, 1-halala tolerance), so the
            // pre-check and this command can never disagree because of float noise — see AmountMatch.
            if (!\App\Services\Payment\AmountMatch::equals($calculatedAmount, $requiredAmount)) {
                $collect = $requiredAmount - $calculatedAmount;

                CompleteIssue::create([
                    'appointment_id'    => $appointmentId,
                    'sales_order_id'    => $salesOrderId,
                    'book_id'           => $bookId,
                    'required_amount'   => $requiredAmount,
                    'calculated_amount' => $calculatedAmount,
                    'body'              => json_encode($body, JSON_UNESCAPED_UNICODE),
                    'error_message'     => 'Amount mismatch',
                ]);

                $appointment->update([
                    'status'  => 'pending',
                    'collect' => $collect,
                    'dy_response' => json_encode([
                        'error' => 'Amount mismatch',
                        'required_amount' => $requiredAmount,
                        'calculated_amount' => $calculatedAmount,
                        'collect' => $collect,
                    ], JSON_UNESCAPED_UNICODE),
                ]);

                $this->error("⚠️ Amount mismatch detected. Collect = {$collect}");
                return Command::FAILURE;
            }

            /**
             * ✅ Step 3.5: per-technician cooldown — hard guard.
             *
             * This command is the ONLY thing that really talks to DY, and it is
             * launched from several places (dispatcher, Tabby/Tamara/ClickPay
             * return+webhook handlers, AppointmentRepository). Only the
             * dispatcher used to check the cooldown, so every other path could
             * send two appointments for the same technician minutes apart.
             * Checking here covers all of them. Waiting (instead of failing) is
             * deliberate: for an online payment the customer has already paid,
             * so the appointment must still be sent — just not too soon.
             */
            $exitCode = $this->waitForTechnicianSlot($appointment);
            if ($exitCode !== null) {
                return $exitCode;
            }

            /**
             * ✅ Step 4: Complete payment
             */

            $appointment->update([
                'dy_body' => json_encode($body, JSON_UNESCAPED_UNICODE),
            ]);

            // Index every serial this appointment is ABOUT to send, the moment dy_body itself is written —
            // deliberately BEFORE the DY365 call below, and regardless of whether that call goes on to
            // succeed or fail. The physical serial was handed to a technician and is being sent for THIS
            // appointment either way; it must not be selectable for a different appointment while that is
            // true, rejection/retry included. This is also what makes the permanent exclusion in
            // singleAppointmentByBookId correct independent of that OTHER appointment's live status later
            // (Cancelled/Deferral included) and independent of how much time has passed since.
            \App\Services\Serials\TransmittedSerialIndexer::syncForAppointment($appointment->fresh());

            $response = app(DyService::class)->completeSuccessPaymentsV2($body);
            $data     = is_array($response) ? $response : (array) $response;

            if (($data['Status'] ?? false) === true) {
                $appointment->update([
                    'complete_flag'      => 1,
                    'dy_response'        => json_encode($data, JSON_UNESCAPED_UNICODE),
                    'complete_v2_calling' => "done:" . now()->format('Y-m-d H:i:s'),
                ]);

                $this->sendStandaloneEvaluationIfEnabled($appointment);

                $this->info("✅ Appointment {$appointmentId} completed successfully.");
                return Command::SUCCESS;
            }

            CompleteIssue::create([
                'appointment_id'    => $appointmentId,
                'sales_order_id'    => $salesOrderId,
                'book_id'           => $bookId,
                'required_amount'   => $requiredAmount,
                'calculated_amount' => $calculatedAmount,
                'body'              => json_encode($body, JSON_UNESCAPED_UNICODE),
                'error_message'     => 'DyService returned unsuccessful response',
            ]);

            $appointment->update([
                'dy_response' => json_encode($data, JSON_UNESCAPED_UNICODE),
                'complete_v2_calling' => "failed:" . now()->format('Y-m-d H:i:s'),
            ]);

            $this->warn("⚠️ Payment API returned unsuccessful response.");
            return Command::FAILURE;
        } catch (\Throwable $e) {
            Log::error("❌ Command failed", [
                'appointment_id' => $appointmentId,
                'error'          => $e->getMessage(),
            ]);

            $appointment->update([
                'dy_response' => json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE),
                'complete_v2_calling' => "exception:" . now()->format('Y-m-d H:i:s'),
            ]);

            $this->error("❌ {$e->getMessage()}");
            return Command::FAILURE;
        }
    }

    /**
     * Blocks (inside this background process only) until the technician's
     * cooldown has passed, then claims the slot by stamping a fresh running:
     * marker while holding a MySQL named lock — so two senders for the same
     * technician can never both pass the check at the same instant, and the
     * claim is visible to the next sender's cooldown check immediately.
     *
     * Returns null when the caller may go ahead and call DY, or an exit code
     * when this command should stop (completed meanwhile, or gave up).
     */
    protected function waitForTechnicianSlot(DirectAppointment $appointment): ?int
    {
        $gate      = app(TechnicianSendCooldown::class);
        $techId    = (string) $appointment->tech_id;
        $lockName  = 'dy-complete-tech-' . $techId;
        $maxWait   = 2 * 60 * 60; // never wait more than 2h
        $startedAt = time();
        $announced = false;

        // One sender per appointment. Webhooks are retried and users retry, so
        // the same appointment can be launched twice; now that a sender may wait
        // for minutes, two of them would both send it once the slot frees up.
        // This session-scoped lock is held until the process exits (never
        // released explicitly), so a duplicate launch just steps aside.
        if ($this->acquireTechnicianLock('dy-complete-appt-' . $appointment->id, 0) === 0) {

            $this->info("ℹ️ Appointment {$appointment->id} is already being handled by another process.");

            return Command::SUCCESS;
        }

        while (true) {
            $lock = $this->acquireTechnicianLock($lockName);

            if ($lock !== 0) { // 1 = locked, -1 = locking unavailable (proceed unlocked)
                try {
                    $fresh = DirectAppointment::find($appointment->id);

                    if ($fresh && (int) $fresh->complete_flag === 1) {
                        $this->info("✅ Appointment {$appointment->id} completed while waiting. Skipping.");
                        return Command::SUCCESS;
                    }

                    $remaining = $gate->remainingSeconds($techId, $appointment->book_id);

                    if ($remaining === null) {
                        $appointment->update([
                            'complete_v2_calling' => 'running:' . now()->format('Y-m-d H:i:s'),
                        ]);

                        return null;
                    }
                } finally {
                    if ($lock === 1) {
                        $this->releaseTechnicianLock($lockName);
                    }
                }
            } else {
                $remaining = 5; // another sender is mid-check; try again shortly
            }

            if ((time() - $startedAt) + $remaining > $maxWait) {
                Log::warning('Cooldown wait exceeded the limit — giving up', [
                    'appointment_id' => $appointment->id,
                    'tech_id'        => $techId,
                    'waited_seconds' => time() - $startedAt,
                ]);

                $appointment->update([
                    'dy_response' => json_encode([
                        'error'  => 'Technician cooldown did not clear in time',
                        'reason' => 'cooldown_wait_exceeded',
                    ], JSON_UNESCAPED_UNICODE),
                    'complete_v2_calling' => 'blocked:' . now()->format('Y-m-d H:i:s'),
                ]);

                return Command::FAILURE;
            }

            if (! $announced) {
                $announced = true;
                Log::info('Technician cooldown active — holding this send', [
                    'appointment_id'    => $appointment->id,
                    'tech_id'           => $techId,
                    'remaining_seconds' => $remaining,
                ]);
            }

            // Re-check at least every 30s: it also keeps the DB connection alive
            // and notices another sender finishing or this appointment completing.
            sleep((int) max(1, min($remaining, 30)));
        }
    }

    protected function acquireTechnicianLock(string $name, int $timeout = 20): int
    {
        try {
            return (int) (DB::selectOne('SELECT GET_LOCK(?, ?) AS l', [$name, $timeout])->l ?? 0);
        } catch (\Throwable $e) {
            // Not MySQL / locking unavailable: still enforce the cooldown, just
            // without mutual exclusion, rather than breaking every completion.
            return -1;
        }
    }

    protected function releaseTechnicianLock(string $name): void
    {
        try {
            DB::select('SELECT RELEASE_LOCK(?)', [$name]);
        } catch (\Throwable $e) {
            // lock is released when the connection closes anyway
        }
    }

    protected function saveIssueAndStop(
        string $message,
        DirectAppointment $appointment,
        int $appointmentId,
        ?string $salesOrderId,
        string $bookId,
        array $body
    ): int {
        Log::warning("⛔ CompleteSuccessPayments stopped", [
            'appointment_id' => $appointmentId,
            'sales_order_id' => $salesOrderId,
            'book_id'        => $bookId,
            'reason'         => $message,
        ]);

        CompleteIssue::create([
            'appointment_id'    => $appointmentId,
            'sales_order_id'    => $salesOrderId,
            'book_id'           => $bookId,
            'required_amount'   => null,
            'calculated_amount' => null,
            'body'              => json_encode($body, JSON_UNESCAPED_UNICODE),
            'error_message'     => $message,
        ]);

        $appointment->update([
            'status'      => 'pending',
            'dy_response' => json_encode([
                'error'  => $message,
                'reason' => 'forced_stop',
            ], JSON_UNESCAPED_UNICODE),
            'complete_v2_calling' => "stopped:" . now()->format('Y-m-d H:i:s'),
        ]);

        $this->error("❌ {$message}");

        return Command::FAILURE;
    }

    /**
     * The one place a standalone evaluation is sent — right after DY365 has just confirmed the completion
     * sync succeeded, never before (see PaymentCompletionDispatcher::dispatch(), which used to send this
     * prematurely, right after only queuing this same command). Gated by standalone_evaluation_active
     * (default on, preserving the previous "evaluations are always sent" behavior unless turned off) —
     * independent of invoice_evaluation_active, which only affects the evaluation link sent alongside an
     * invoice (InvoiceWhatsAppSenderService), a completely separate send.
     */
    protected function sendStandaloneEvaluationIfEnabled(DirectAppointment $appointment): void
    {
        if (! \App\Models\Setting::isActive('standalone_evaluation_active', true)) {
            return;
        }

        if (empty($appointment->customer_phone) || empty($appointment->order_type)) {
            Log::warning('Skipping standalone evaluation dispatch due to missing phone or order type', [
                'appointment_id' => $appointment->id,
                'customer_phone' => $appointment->customer_phone,
                'order_type'     => $appointment->order_type,
            ]);

            return;
        }

        try {
            app(\App\Http\Controllers\Api\Evaluation\EvaluationMessageController::class)->createAndSendEvaluation(
                $appointment->customer_phone,
                $appointment->order_type,
                $appointment->book_id
            );
        } catch (\Throwable $e) {
            // The Dynamics sync itself already succeeded and is not rolled back for this — a failure to
            // send the evaluation afterward is logged, not allowed to turn a genuinely successful
            // completion into a failed command run.
            Log::warning('Standalone evaluation send failed after a successful completion', [
                'appointment_id' => $appointment->id,
                'book_id'        => $appointment->book_id,
                'error'          => $e->getMessage(),
            ]);
        }
    }

    protected function fail(
        string $message,
        DirectAppointment $appointment,
        int $appointmentId,
        array $body = [],
        ?string $salesOrderId = null,
        ?string $bookId = null
    ): int {
        return $this->saveIssueAndStop(
            $message,
            $appointment,
            $appointmentId,
            $salesOrderId,
            $bookId ?? ($appointment->book_id ?? 'unknown'),
            $body
        );
    }
}
