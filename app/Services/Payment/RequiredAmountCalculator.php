<?php

namespace App\Services\Payment;


class RequiredAmountCalculator
{

    public function calculate(float $requiredAmount, float $paidAmount, float $usedBalance, float $discount = 0): float
    {
        $remaining = max(0, $requiredAmount - $paidAmount - $discount);

        if ($remaining > 0) {
            $remaining = max(0, $remaining - $usedBalance);
        }

        return round($remaining, 2);
    }

    public function calculateUsedBalanceApplied(float $requiredAmount, float $paidAmount, float $usedBalance, float $discount = 0): float
    {
        $remaining = max(0, $requiredAmount - $paidAmount - $discount);

        if ($remaining > 0) {
            return round(min($usedBalance, $remaining), 2);
        }

        return 0.0;
    }
}
