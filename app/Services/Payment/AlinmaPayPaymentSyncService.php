<?php

namespace App\Services\Payment;

use App\Models\DirectAppointment;
use App\Models\DirectAppointmentPayment;
use App\Models\Setting;
use Illuminate\Support\Facades\Log;

/**
 * Reconciles a DirectAppointmentPayment against AlinmaPay's actual, live transaction status via
 * inquiry() — the exact same role ClickPayPaymentSyncService plays for ClickPay (and
 * TabbyPaymentSyncService/TamaraPaymentSyncService for theirs). Deliberately re-queries AlinmaPay rather
 * than trusting the receipt callback's own decrypted body directly, for the same reason ClickPay's
 * newHandleCallback does: one shared, re-usable "ask the gateway what's actually true right now" method,
 * callable from both the callback and a manual/polling sync endpoint.
 */
class AlinmaPayPaymentSyncService
{
    public function __construct(
        private readonly AlinmaPayService $alinmaPay,
    ) {}

    /**
     * @return array{
     *     previous_local_status: string,
     *     alinmapay_response_code: string|null,
     *     new_local_status: string,
     *     changed: bool,
     *     verified_authorised: bool,
     * }
     */
    public function syncPayment(DirectAppointmentPayment $payment): array
    {
        $previousStatus = $payment->status;

        // gateway_order_id is the freshly-generated value AlinmaPayService::createInvoiceNew() actually
        // sent as order.orderId — the one AlinmaPay's own records are keyed by, deliberately never
        // reference_id itself (see that method's own docblock for why: a repeated order.orderId gets
        // "A transaction is already in progress" rejected). Falls back to reference_id only for a row
        // created before this column existed, where the two did briefly mean the same thing.
        $orderId = $payment->gateway_order_id ?: $payment->reference_id;

        if (! $orderId) {
            throw new \RuntimeException('No AlinmaPay order reference (gateway_order_id/reference_id) on this payment record.');
        }

        // inquiry()'s $referenceId must be AlinmaPay's OWN transaction id — payment_id, never $orderId
        // (see inquiry()'s own docblock: passing our own order.orderId there got rejected in production
        // with "Invalid tran message id"). $orderId is still correct for inquiry()'s second argument.
        if (! $payment->payment_id) {
            throw new \RuntimeException('No AlinmaPay payment_id on this payment record — cannot query a transaction AlinmaPay never confirmed.');
        }

        $data = $this->alinmaPay->inquiry($payment->payment_id, $orderId, (float) $payment->price);

        $responseCode = isset($data['responseCode']) ? (string) $data['responseCode'] : null;

        Log::info('Syncing AlinmaPay payment status.', [
            'order_id'         => $orderId,
            'previous_status'  => $previousStatus,
            'alinmapay_status' => $responseCode,
        ]);

        // Only "000" is paid; "001" is "Transaction Initiated" (NOT approved); only a real decline fails the
        // payment. Request/setup errors such as 660 "Invalid tran message id" change nothing — see
        // AlinmaPayResponseCode.
        $verdict = AlinmaPayResponseCode::classify($responseCode);
        $verifiedAuthorised = $verdict === AlinmaPayResponseCode::PAID;

        if ($verifiedAuthorised) {
            $this->markPaymentPaid($payment);
        } elseif ($verdict === AlinmaPayResponseCode::DECLINED) {
            $this->markPaymentFailed($payment, (string) $responseCode);
        } elseif ($verdict === AlinmaPayResponseCode::INCONCLUSIVE && $responseCode !== null) {
            Log::warning('AlinmaPay inquiry returned a request/setup error — payment status left unchanged.', [
                'order_id'      => $orderId,
                'payment_id'    => $payment->payment_id,
                'reference_id'  => $payment->reference_id,
                'response_code' => $responseCode,
                'description'   => $data['responseDescription'] ?? null,
            ]);
        }
        // PENDING / no response code at all: leave the local status alone.

        $payment->refresh();

        return [
            'previous_local_status'   => $previousStatus,
            'alinmapay_response_code' => $responseCode,
            'new_local_status'        => $payment->status,
            'changed'                 => $previousStatus !== $payment->status,
            'verified_authorised'     => $verifiedAuthorised,
            'verdict'                 => $verdict,
        ];
    }

    /**
     * Marks the payment paid from a decrypted AlinmaPay callback, for when the inquiry could not answer.
     * Requires responseCode "000" and the exact amount of this payment; otherwise nothing changes. Never
     * marks anything failed. Returns whether it marked the payment paid.
     */
    public function confirmPaidFromCallback(DirectAppointmentPayment $payment, array $callback): bool
    {
        $responseCode = (string) ($callback['responseCode'] ?? '');
        $charged      = $callback['amountDetails']['amount'] ?? null;

        $amountMatches = is_numeric($charged) && abs((float) $charged - (float) $payment->price) < 0.005;

        if (AlinmaPayResponseCode::classify($responseCode) !== AlinmaPayResponseCode::PAID || ! $amountMatches) {
            Log::info('AlinmaPay callback result not used to mark paid.', [
                'reference_id'  => $payment->reference_id,
                'response_code' => $responseCode,
                'charged'       => $charged,
                'expected'      => $payment->price,
            ]);

            return false;
        }

        Log::info('AlinmaPay payment confirmed paid from the encrypted callback (inquiry could not answer).', [
            'reference_id'   => $payment->reference_id,
            'payment_id'     => $payment->payment_id,
            'transaction_id' => $callback['transactionId'] ?? null,
            'amount'         => $charged,
        ]);

        $this->markPaymentPaid($payment);

        return true;
    }

    private function markPaymentPaid(DirectAppointmentPayment $payment): void
    {
        if ($payment->status === 'paid') {
            return;
        }

        $payment->update(['status' => 'paid']);

        $appointment = DirectAppointment::where('sales_order_id', $payment->sales_order_id)
            ->orderByDesc('id')
            ->first();

        if (! $appointment) {
            Log::warning('DirectAppointment not found while marking AlinmaPay payment paid.', [
                'payment_id'     => $payment->payment_id,
                'reference_id'   => $payment->reference_id,
                'sales_order_id' => $payment->sales_order_id,
            ]);

            return;
        }

        $appointment->collect = max(0, (float) $appointment->collect - (float) $payment->price);
        $appointment->save();

        $this->recalculateAppointment($payment);

        Log::info('AlinmaPay payment marked as paid.', [
            'payment_id'   => $payment->payment_id,
            'reference_id' => $payment->reference_id,
        ]);
    }

    private function markPaymentFailed(DirectAppointmentPayment $payment, string $reason): void
    {
        if ($payment->status === 'paid') {
            Log::warning('Attempted to mark already paid AlinmaPay payment as failed.', [
                'payment_id'   => $payment->payment_id,
                'reference_id' => $payment->reference_id,
                'reason'       => $reason,
            ]);

            return;
        }

        $payment->update(['status' => 'failed']);

        Log::info('AlinmaPay payment marked as failed.', [
            'payment_id'   => $payment->payment_id,
            'reference_id' => $payment->reference_id,
            'reason'       => $reason,
        ]);
    }

    private function recalculateAppointment(DirectAppointmentPayment $payment): void
    {
        $appointment = DirectAppointment::where('sales_order_id', $payment->sales_order_id)
            ->orderByDesc('id')
            ->first();

        if (! $appointment) {
            return;
        }

        $paidSum  = (float) $appointment->payments()->where('status', 'paid')->sum('price');
        $discount = (float) ($appointment->discount ?? 0);
        $required = (float) ($appointment->required_amount ?? 0);

        // Same shared calculator/flag/fetcher as ClickPay/Tabby/Tamara's own recalculateAppointment() —
        // single source of truth, not duplicated here.
        if (Setting::isActive('new_required_amount_calculation_active')) {
            $appointmentData = app(DynamicsAppointmentDataFetcher::class)->fetch($appointment);

            $dyRequiredAmount = (float) ($appointmentData['required_amount'] ?? $required);
            $paidAmount       = (float) ($appointmentData['PaidAmount'] ?? 0);
            $usedBalance      = abs((float) ($appointmentData['used_balance'] ?? 0));

            $required = app(RequiredAmountCalculator::class)
                ->calculate($dyRequiredAmount, $paidAmount, $usedBalance);
        }

        $allPaid = $required > 0 && abs(($paidSum + $discount) - $required) < 0.01;

        if ($allPaid) {
            $appointment->update(['status' => 'paid', 'collect' => 0]);
        }
    }
}
