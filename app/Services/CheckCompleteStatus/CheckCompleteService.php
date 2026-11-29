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

        // Read regardless of the flag below, and kept at this raw value (never reassigned by it) — used
        // only for usedBalanceApplied further down, which needs the same, un-adjusted inputs
        // PaymentCompletionDispatcher::dispatch() itself uses for its own identical reporting purpose, not
        // whatever $requiredAmount becomes after the flag-gated recalculation right below.
        $rawRequiredAmount = $requiredAmount;
        $paidAmount  = (float) ($singleAppointment['PaidAmount'] ?? 0);
        $usedBalance = abs((float) ($singleAppointment['used_balance'] ?? 0));

        // ✅ Same shared calculator/flag as sendPaymentLinks/completeAppointment/
        // checkPaymentStatus/PaymentCompletionDispatcher — this was the one
        // place in the whole required_amount rework that still compared
        // against the RAW DY365 value, causing a guaranteed amount_mismatch
        // for any appointment where PaidAmount/used_balance actually
        // reduced what's owed (the local required_amount had already been
        // correctly recalculated by sendPaymentLinks(), but this method
        // never applied the same formula to what it compares it against).
        if (\App\Models\Setting::isActive('new_required_amount_calculation_active')) {
            $requiredAmount = app(\App\Services\Payment\RequiredAmountCalculator::class)
                ->calculate($requiredAmount, $paidAmount, $usedBalance);
        }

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

        $discount = (float) ($directAppointment->discount ?? 0);

        // used_balance covers whatever discount+paid didn't — e.g. required_amount=30, discount=10,
        // used_balance=30: only 20 is ever "used" here, not the full 30, matching exactly what
        // PaymentCompletionDispatcher::dispatch() reports to DY365 as UsedBalance for this same appointment.
        // $paid (the local 'paid' payments sum, added separately into $total below) must be included here
        // too, alongside DY365's own PaidAmount — confirmed in production as a real, non-float-related 1-
        // cent mismatch otherwise: required=95.57, discount=95.56, local paid=0.01 — without $paid folded in
        // here, usedBalanceApplied is computed as if that 0.01 payment didn't exist, so it's effectively
        // counted twice (once directly as $paid, once more by leaving usedBalanceApplied too high by the
        // same amount), making $total come out a genuine 95.58, not 95.57.
        $usedBalanceApplied = app(\App\Services\Payment\RequiredAmountCalculator::class)
            ->calculateUsedBalanceApplied($rawRequiredAmount, $paidAmount + $paid, $usedBalance, $discount);

        $total = $paid + $discount + $usedBalanceApplied;

        // Comparing as exact integer cents (round(x * 100)), not raw floats — summing several
        // separately-computed floats (paid + discount + usedBalanceApplied) can still accumulate a tiny
        // binary floating-point error even once the underlying amounts genuinely match exactly, and
        // integer arithmetic has no such representation error at all.
        if ((int) round($requiredAmount * 100) !== (int) round($total * 100)) {
            return [
                'ok'       => false,
                'reason'   => 'amount_mismatch',
                'required' => $requiredAmount,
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
