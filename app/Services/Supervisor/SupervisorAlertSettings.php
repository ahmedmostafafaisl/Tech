<?php

namespace App\Services\Supervisor;

use App\Models\Setting;

/**
 * Configurable thresholds for the Needs Attention list and the alerts (settings table). Read by the panel;
 * changed only by Support / super_admin (PUT /api/support/supervisors/alert-settings).
 */
final class SupervisorAlertSettings
{
    /** key => [default, min, max] */
    public const KEYS = [
        'supervisor_alert_stuck_completion_minutes' => [15, 5, 1440],
        'supervisor_alert_pending_payment_minutes'  => [30, 5, 10080],
        'supervisor_alert_transfer_days'            => [3, 1, 60],
        'supervisor_alert_no_login_after_hour'      => [10, 0, 23],   // Riyadh hour after which "no login today" counts
        'supervisor_alert_lookback_days'            => [7, 1, 31],    // how far back the list looks
    ];

    public static function get(string $key): int
    {
        [$default, $min, $max] = self::KEYS[$key];

        return max($min, min($max, (int) Setting::get($key, $default)));
    }

    public static function all(): array
    {
        $out = [];
        foreach (array_keys(self::KEYS) as $key) {
            $out[$key] = self::get($key);
        }

        return $out;
    }

    /** @param array<string,int> $values validated against KEYS */
    public static function update(array $values): array
    {
        foreach ($values as $key => $value) {
            if (isset(self::KEYS[$key])) {
                Setting::updateOrCreate(['key' => $key], ['value' => (string) (int) $value]);
            }
        }

        return self::all();
    }

    public static function rules(): array
    {
        $rules = [];
        foreach (self::KEYS as $key => [, $min, $max]) {
            $rules[$key] = "sometimes|integer|min:{$min}|max:{$max}";
        }

        return $rules;
    }
}
