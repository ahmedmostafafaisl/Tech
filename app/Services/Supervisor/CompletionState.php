<?php

namespace App\Services\Supervisor;

use App\Models\DirectAppointment;
use App\Models\Setting;
use Carbon\Carbon;

/**
 * Reads an appointment's DY365 completion state from complete_v2_calling ("{state}:{Y-m-d H:i:s}", written by
 * PaymentCompletionDispatcher / CompleteSuccessPaymentsCommand). Read-only.
 *
 * States: not_sent, running, stuck (running for longer than supervisor_alert_stuck_completion_minutes),
 * done, blocked (a business validation stopped it), failed / exception (technical failure while sending),
 * stopped (sending was interrupted).
 */
final class CompletionState
{
    /** Technical failures a supervisor may retry (approved: failed and exception only). */
    public const RETRYABLE = ['failed', 'exception'];

    public static function of(DirectAppointment $appointment): array
    {
        $marker = trim((string) ($appointment->complete_v2_calling ?? ''));
        $state = 'not_sent';
        $since = null;

        if ($marker !== '' && preg_match('/^(running|done|blocked|failed|exception|stopped):\s*(.*)$/', $marker, $m)) {
            $state = $m[1];
            try {
                $since = $m[2] !== '' ? Carbon::parse($m[2]) : null;
            } catch (\Throwable) {
                $since = null;
            }
        } elseif ((int) ($appointment->complete_flag ?? 0) === 1) {
            $state = 'done';
        }

        if ($state === 'running' && $since && $since->diffInMinutes(now()) >= self::stuckMinutes()) {
            $state = 'stuck';
        }

        return [
            'state'          => $state,
            'since'          => $since?->toDateTimeString(),
            'failure_reason' => in_array($state, ['failed', 'exception', 'blocked'], true)
                ? self::reasonFromResponse($appointment->dy_response)
                : null,
        ];
    }

    public static function stuckMinutes(): int
    {
        return max(1, (int) Setting::get('supervisor_alert_stuck_completion_minutes', 15));
    }

    /** The human message in DY365's stored response (no payload, no customer data), at most 300 chars. */
    public static function reasonFromResponse(mixed $response): ?string
    {
        if ($response === null || $response === '') {
            return null;
        }

        $decoded = is_string($response) ? json_decode($response, true) : $response;

        if (is_array($decoded)) {
            foreach (['Message', 'message', 'ErrorMessage', 'error_message', 'error', 'Error', 'detail'] as $key) {
                if (isset($decoded[$key]) && is_scalar($decoded[$key]) && trim((string) $decoded[$key]) !== '') {
                    return mb_substr(trim((string) $decoded[$key]), 0, 300);
                }
            }

            return null;
        }

        return is_string($response) ? mb_substr(strip_tags($response), 0, 300) : null;
    }
}
