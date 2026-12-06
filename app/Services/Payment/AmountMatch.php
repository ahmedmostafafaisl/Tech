<?php

namespace App\Services\Payment;

/**
 * The one "do these two SAR amounts match?" rule used by the completion pipeline: compared as whole
 * halalas (cents), allowing a difference of at most 1 halala.
 *
 * Why 1 halala: DY365 can report a PaidAmount rounded differently from its own RequiredAmount — e.g.
 * APP001757102: RequiredAmount 719.09 (sum of lines) vs PaidAmount 719.10 (what Tabby actually charged).
 * That pure rounding gap blocked store-attachments with amount_mismatch. Compared in integer halalas,
 * not floats, so the result never depends on float noise (719.10 - 719.09 is not exactly 0.01).
 */
final class AmountMatch
{
    public const TOLERANCE_HALALAS = 1;

    public static function halalas(float $amount): int
    {
        return (int) round($amount * 100);
    }

    public static function equals(float $a, float $b): bool
    {
        return abs(self::halalas($a) - self::halalas($b)) <= self::TOLERANCE_HALALAS;
    }
}
