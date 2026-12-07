<?php

namespace App\Services\Payment;

/**
 * How much of DY365's own PaidAmount actually applies to an appointment, and how much was overpaid.
 *
 * Order the required amount is covered in: discount (already capped at required), then local 'paid'
 * payments, then DY365's PaidAmount, then the wallet (used balance). Only DY365's PaidAmount is trimmed: it is
 * the one figure we report back to DY365 ourselves, so sending just the applied part makes the completion body
 * (SalesLines + Discount + PaidAmount + UsedBalance) sum exactly to the required amount.
 *
 * Example APP001765741: required 699, PaidAmount 1398 (paid for two coolers, kept one), no local payments,
 * no discount, no wallet -> applied 699, overpaid 699.
 *
 * Local payments are never trimmed (they are real gateway transactions sent line by line): if they alone
 * exceed what's left after the discount, the excess is still counted in overpaid_amount, and the amount check
 * still reports amount_mismatch.
 */
final class PaidAmountApplication
{
    /**
     * @return array{applied_paid_amount: float, overpaid_amount: float, used_balance_applied: float}
     */
    public static function compute(
        float $requiredAmount,
        float $discount,
        float $localPaid,
        float $dyPaidAmount,
        float $totalUsedBalance
    ): array {
        $leftForDyPaid = max(0.0, $requiredAmount - $discount - $localPaid);
        $appliedPaid = round(min(max(0.0, $dyPaidAmount), $leftForDyPaid), 2);

        // Same calculation as before, now fed the applied amount; identical result, since the wallet only
        // ever covers what is still left after everything paid.
        $usedBalanceApplied = app(RequiredAmountCalculator::class)->calculateUsedBalanceApplied(
            $requiredAmount,
            $appliedPaid + $localPaid,
            $totalUsedBalance,
            $discount
        );

        $received = max(0.0, $dyPaidAmount) + $localPaid + $discount + $usedBalanceApplied;
        $overpaid = round(max(0.0, $received - $requiredAmount), 2);

        return [
            'applied_paid_amount' => $appliedPaid,
            'overpaid_amount' => $overpaid,
            'used_balance_applied' => (float) $usedBalanceApplied,
        ];
    }
}
