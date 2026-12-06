<?php

namespace App\Services\Payment;

/**
 * The `message` key returned when PaymentCompletionDispatcher::preCheck() blocks an appointment
 * (store-attachments and the completion-form submit). The app translates these keys; `reason` is still
 * returned alongside unchanged, for logs and older app versions.
 */
final class AppointmentEligibilityMessage
{
    public const INSTALLMENT_STATUS_ITEM_MISMATCH = 'appointment_error_installment_status_item_mismatch';
    public const AMOUNT_MISMATCH = 'appointment_error_amount_mismatch';
    public const COOLDOWN_ACTIVE = 'appointment_error_cooldown_active';
    public const STOCK_MISMATCH = 'appointment_error_stock_mismatch';

    /** Used for any reason not listed below (appointment_not_found, blocked, unknown, ...). */
    public const FALLBACK = 'Appointment is not eligible for submission.';

    private const MAP = [
        // Sales-line / installment-status rules
        'installment_status_item_mismatch' => self::INSTALLMENT_STATUS_ITEM_MISMATCH,
        'fes_tech_visit_dlv_fee1_conflict' => self::INSTALLMENT_STATUS_ITEM_MISMATCH,
        'total_sum_validation_lower_than_500_missing_delivery_fee' => self::INSTALLMENT_STATUS_ITEM_MISMATCH,
        'total_sum_validation_500_or_more_unexpected_delivery_fee' => self::INSTALLMENT_STATUS_ITEM_MISMATCH,
        'item_exclusivity_violation' => self::INSTALLMENT_STATUS_ITEM_MISMATCH,

        // Payment amounts
        'amount_mismatch' => self::AMOUNT_MISMATCH,
        'no_paid_payments' => self::AMOUNT_MISMATCH,
        'required_amount_not_found' => self::AMOUNT_MISMATCH,

        // Per-technician cooldown (appointment_cooldown_minutes)
        'cooldown_active' => self::COOLDOWN_ACTIVE,

        // Stock
        'insufficient_stock' => self::STOCK_MISMATCH,
    ];

    public static function for(?string $reason): string
    {
        return self::MAP[(string) $reason] ?? self::FALLBACK;
    }

    /** The 422 body both endpoints return; adds `timer` (seconds) when the cooldown blocked it. */
    public static function body(array $check, bool $withStatus = true): array
    {
        $reason = $check['reason'] ?? 'unknown';

        $body = [
            'message' => self::for($reason),
            'reason' => $reason,
        ];

        if ($withStatus) {
            $body = ['status' => 'error'] + $body;
        }

        if ($reason === 'cooldown_active' && isset($check['timer'])) {
            $body['timer'] = $check['timer'];
        }

        return $body;
    }
}
