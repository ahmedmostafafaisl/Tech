<?php

namespace App\Services\CheckCompleteStatus;

use App\Models\DirectAppointment;
use App\Models\DirectAppointmentPayment;
use App\Services\Payment\PaymentCompletionValidator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Log;

class CheckCompleteService
{


    public function checkPayments(string $book_id, array $body): array
    {
        /**
         * 🔴 Shared validation
         */
        $validation = PaymentCompletionValidator::validate($body);

        if (!$validation['ok']) {
            return $validation;
        }

        /**
         * 🟡 Required amount
         */
        $singleAppointment = app(\App\Http\Controllers\Api\NewDirectIntegrationController::class)
            ->refSingleAppointmentByBookId($book_id);

        if (
            !$singleAppointment ||
            !isset($singleAppointment['required_amount']) ||
            $singleAppointment['required_amount'] === 'not found'
        ) {
            return [
                'ok'     => false,
                'reason' => 'required_amount_not_found',
            ];
        }

        $requiredAmount = (float) $singleAppointment['required_amount'];

        // Never reassigned — the one, true value everything below is ultimately compared against (see the
        // full equation further down for why).
        $rawRequiredAmount = $requiredAmount;
        $paidAmount  = (float) ($singleAppointment['PaidAmount'] ?? 0);
        $usedBalance = abs((float) ($singleAppointment['used_balance'] ?? 0));

        $newCalculationActive = \App\Models\Setting::isActive('new_required_amount_calculation_active');

        /**
         * 🟢 Latest appointment
         */
        $directAppointment = DirectAppointment::where('book_id', $book_id)
            ->latest('id')
            ->first();

        if (!$directAppointment) {
            return [
                'ok'     => false,
                'reason' => 'appointment_not_found',
            ];
        }

        /**
         * 🟢 Total paid
         */
        $paid = (float) $directAppointment->payments()
            ->where('status', 'paid')
            ->sum('price');

        // Discount/UsedBalance/PaidAmount sent to DY365 (in the body this validates) must sum to EXACTLY
        // DY365's own rawRequiredAmount — never TotalAmountSum. Confirmed directly, with a concrete
        // counter-example: DY365 DOES count UsedBalance normally when rawRequiredAmount is still genuinely
        // positive (required=500, discount=200, PaidAmount=100, UsedBalance=200 → sums to 500, accepted).
        // But once rawRequiredAmount reaches 0 — DY365 has already, internally decided the wallet alone
        // covers everything, before this call ever happens — it does not expect or accept an additional
        // UsedBalance claim on top of that: a request sending the full, uncapped local discount with
        // UsedBalance computed against TotalAmountSum was rejected with DY365's own "Amount mismatch" (its
        // required_amount=0, calculated_amount=200 — Discount+PaidAmount alone, UsedBalance silently never
        // counted at all in that case). Capping $discount at $rawRequiredAmount here keeps this check
        // consistent with what PaymentCompletionDispatcher::dispatch()/preCheck() now actually send.
        $discount = min((float) ($directAppointment->discount ?? 0), $rawRequiredAmount);

        if ($newCalculationActive) {
            $usedBalanceApplied = app(\App\Services\Payment\RequiredAmountCalculator::class)
                ->calculateUsedBalanceApplied($rawRequiredAmount, $paidAmount + $paid, $usedBalance, $discount);

            $total = $paidAmount + $paid + $discount + $usedBalanceApplied;
        } else {
            // Flag off — original, unchanged behavior: used_balance (and DY365's own PaidAmount) play no
            // part in this check at all.
            $total = $paid + $discount;
        }

        // Comparing as exact integer cents (round(x * 100)), not raw floats — summing several
        // separately-computed floats can still accumulate a tiny binary floating-point error even once the
        // underlying amounts genuinely match exactly, and integer arithmetic has no such representation
        // error at all.
        if ((int) round($rawRequiredAmount * 100) !== (int) round($total * 100)) {
            return [
                'ok'       => false,
                'reason'   => 'amount_mismatch',
                'required' => $rawRequiredAmount,
                'paid'     => $total,
            ];
        }

        return ['ok' => true];
    }


    /**
     * The single, consolidated technician-ownership check. This used to exist as three near-identical
     * copies (authorizeTechOrFail, authorizeTechOrFail_new, authorizeTechOrFail2) with different comparison
     * strictness, used inconsistently across controllers — a maintenance risk, since a future fix made to
     * one could easily be missed in the others. This is now the only one, using the strictest of the three
     * comparisons (explicit empty-string guard + strict string equality), which is a pure safety
     * improvement over the original loose `!=`: every $worker/tech_id pair that was correctly authorized
     * before still is (both are always plain numeric-looking id values in practice), and nothing that
     * previously passed only because of a `!=` type-juggling edge case can slip through silently now.
     */
    public function authorizeTechOrFail($worker, $comment = null): void
    {
        $user = auth()->user();

        $techId = (string) ($user->tech_id ?? $user->technician_rec_id ?? '');
        $worker = (string) ($worker ?? '');

        if (!$user || $techId === '' || $techId !== $worker) {
            $logMessage = $comment ?? "Unauthorized attempt by tech_id: " . ($techId ?: 'guest');

            Log::warning($logMessage, [
                'auth_user_id'     => $user->id ?? null,
                'auth_tech_id'     => $techId,
                'expected_tech_id' => $worker,
            ]);

            abort(response()->json([
                'status' => 'error',
                'message' => 'You must update the appointments'
            ], 403));
        }

        // Authorized → simply continue
    }


    public function checkDuplicatePayment($sales_order_id, $paymentType, $price, $referenceId)
    {
        // Normalize payment type to lowercase
        $paymentTypeLower = strtolower($paymentType);

        // Only check for these online payment types
        $onlineTypes = ['tabby', 'tabi', 'tamara'];

        if (!in_array($paymentTypeLower, $onlineTypes)) {
            return false; // Not relevant
        }

        // Normalize reference ID (remove # from start/end)
        $normalizedRef = trim($referenceId, '#');

        // Get existing payments with same sales_order_id, payment_type, and price
        $existingPayments = DirectAppointmentPayment::where('sales_order_id', $sales_order_id)
            ->whereRaw('LOWER(payment_type) = ?', [$paymentTypeLower])
            ->where('price', $price)
            ->get()
            ->filter(function ($payment) use ($normalizedRef) {
                $dbRef = trim($payment->reference_id, '#');
                return $dbRef === $normalizedRef;
            });

        if ($existingPayments->isNotEmpty()) {
            // Loop through the matched payments
            foreach ($existingPayments as $payment) {
                // Call TamaraService to get the status
                if ($paymentTypeLower === 'tamara') {
                    $allowedStatuses = ['approved', 'authorised', 'fully_captured'];

                    try {
                        $response = app('App\Services\Payment\TamaraService')->getOrderStatus($payment->payment_id);
                    } catch (\Throwable $e) {
                        // A failed lookup (e.g. an invalid/blank stored
                        // payment_id) isn't proof of a duplicate — treat
                        // it as "not verified" and let the request
                        // continue, rather than crashing the whole call.
                        \Illuminate\Support\Facades\Log::warning('Tamara duplicate-check lookup failed.', [
                            'payment_id'   => $payment->payment_id,
                            'reference_id' => $payment->reference_id,
                            'error'        => $e->getMessage(),
                        ]);
                        continue;
                    }

                    // Check if status indicates an active/approved payment
                    if (isset($response['status']) && in_array(strtolower($response['status']), $allowedStatuses)) {
                        $payment->status = 'paid';
                        $payment->save();
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Duplicate payment detected for this appointment'
                        ], 400);
                    }
                } else if ($paymentTypeLower === 'tabby' || $paymentTypeLower === 'tabi') {
                    $allowedStatuses = ['AUTHORIZED', 'CLOSED', 'CAPTURED'];

                    try {
                        $response = app(\App\Services\Payment\TabbyService::class)
                            ->retrieveTabbyPayment($payment->payment_id);
                    } catch (\Throwable $e) {
                        // Same reasoning as the Tamara branch above — this
                        // is the exact bug that was crashing sendPaymentLinks()
                        // with a 500 whenever a stored payment_id didn't
                        // correspond to a real Tabby payment (e.g. HTTP
                        // 404 "no such payment").
                        \Illuminate\Support\Facades\Log::warning('Tabby duplicate-check lookup failed.', [
                            'payment_id'   => $payment->payment_id,
                            'reference_id' => $payment->reference_id,
                            'error'        => $e->getMessage(),
                        ]);
                        continue;
                    }

                    // Check if status indicates an active/approved payment
                    if (is_array($response) && isset($response['status'])) {

                        $status = strtoupper($response['status']); // normalize

                        if (in_array($status, $allowedStatuses, true)) {
                            $payment->status = 'paid';
                            $payment->save();

                            return response()->json([
                                'status' => 'error',
                                'message' => 'Duplicate payment detected for this appointment'
                            ], 400);
                        }
                    }
                }
            }
        }

        // No active duplicate found → proceed
        return true;
    }
}
