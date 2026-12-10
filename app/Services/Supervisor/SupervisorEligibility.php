<?php

namespace App\Services\Supervisor;

use App\Models\DirectAppointment;
use App\Services\Payment\AppointmentEligibilityMessage;
use App\Services\Payment\PaymentCompletionDispatcher;

/**
 * The completion eligibility check (PaymentCompletionDispatcher::preCheck — the existing business rules), as a
 * supervisor may see it.
 *
 * Cooldown is excluded from the supervisor panel: when the check stops on the technician cooldown the
 * supervisor sees reason "waiting_period_active" and a fixed message, never the minutes left (preCheck's
 * "timer") or any way to clear it. Nothing here changes the cooldown or the check.
 */
class SupervisorEligibility
{
    public const WAITING_REASON = 'waiting_period_active';
    public const WAITING_MESSAGE = 'Waiting period active: this appointment cannot be sent yet. Try again later.';
    public const WAITING_MESSAGE_AR = 'فترة انتظار نشطة: لا يمكن إرسال هذا الموعد الآن. حاول لاحقًا.';

    public function __construct(private readonly PaymentCompletionDispatcher $dispatcher) {}

    /**
     * Checks the appointment as a retry would face it: a failed/exception marker is ignored (the retry clears
     * it), everything else (amounts, stock, cooldown...) is checked as usual. Reads only.
     */
    public function check(DirectAppointment $appointment, bool $ignoreFailureMarker = false): array
    {
        $subject = $appointment;

        if ($ignoreFailureMarker) {
            $subject = clone $appointment; // in memory only — never saved
            $subject->complete_v2_calling = null;
        }

        return self::sanitize($this->dispatcher->preCheck($subject));
    }

    /** preCheck / dispatch result -> what a supervisor may see. */
    public static function sanitize(array $check): array
    {
        $reason = $check['reason'] ?? null;
        $ok = (bool) ($check['ok'] ?? false);
        $skipped = (bool) ($check['skipped'] ?? false);

        if ($reason === 'cooldown_active') {
            return [
                'eligible'   => false,
                'reason'     => self::WAITING_REASON,
                'message'    => self::WAITING_MESSAGE,
                'message_ar' => self::WAITING_MESSAGE_AR,
            ];
        }

        $out = [
            'eligible' => $ok && ! $skipped,
            'reason'   => $reason,
            'message'  => $ok && ! $skipped ? null : AppointmentEligibilityMessage::for($reason),
        ];

        if ($skipped) {
            $out['skipped'] = true;
        }

        if (! $ok && isset($check['detail']) && is_scalar($check['detail'])) {
            $out['detail'] = (string) $check['detail'];
        }

        return $out;
    }
}
