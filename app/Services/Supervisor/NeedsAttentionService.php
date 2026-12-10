<?php

namespace App\Services\Supervisor;

use App\Models\CompleteIssue;
use App\Models\User;
use App\Repositories\Interfaces\SupervisorRepositoryInterface;
use App\Services\Technician\TechnicianStatus;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds a supervisor's "Needs attention" list from data the system already stores — it changes nothing.
 *
 * | type              | severity | source                                                                   |
 * |-------------------|----------|--------------------------------------------------------------------------|
 * | failed_completion | critical | complete_v2_calling failed:/exception:                                     |
 * | stuck_completion  | high     | running: older than supervisor_alert_stuck_completion_minutes            |
 * | amount_mismatch   | high     | complete_issues on an appointment not yet completed                       |
 * | pending_payment   | medium   | payment pending longer than supervisor_alert_pending_payment_minutes     |
 * | no_login          | medium   | appointments today (appointments table) and no sign-in or activity today  |
 * | status_mismatch   | medium   | users.status differs from DY365's dy_status                               |
 * | transfer_pending  | low      | transfer order still Drafted after supervisor_alert_transfer_days         |
 *
 * Only the last supervisor_alert_lookback_days are scanned. Ordered by severity, then oldest first.
 */
class NeedsAttentionService
{
    public const SEVERITY_RANK = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];

    /** Types that also produce a push notification. */
    public const NOTIFIABLE = ['failed_completion', 'stuck_completion', 'amount_mismatch'];

    public function __construct(private readonly SupervisorRepositoryInterface $repository) {}

    public function forSupervisor(User $supervisor, ?array $types = null): Collection
    {
        $technicians = SupervisorTeam::technicians($supervisor)->get(['id', 'username', 'tech_id', 'phone', 'status', 'dy_status']);

        if ($technicians->isEmpty()) {
            return collect();
        }

        $byTechId = $technicians->keyBy(fn($t) => (string) $t->tech_id);
        $techIds = $technicians->pluck('tech_id')->filter()->map(fn($v) => (string) $v)->values();
        $since = now()->subDays(SupervisorAlertSettings::get('supervisor_alert_lookback_days'));

        $want = fn(string $type) => $types === null || in_array($type, $types, true);
        $items = collect();

        if ($want('failed_completion') || $want('stuck_completion')) {
            $items = $items->merge($this->completionItems($techIds, $byTechId, $since, $want));
        }
        if ($want('amount_mismatch')) {
            $items = $items->merge($this->amountMismatchItems($techIds, $byTechId, $since));
        }
        if ($want('pending_payment')) {
            $items = $items->merge($this->pendingPaymentItems($techIds, $byTechId, $since));
        }
        if ($want('status_mismatch')) {
            $items = $items->merge($this->statusMismatchItems($technicians));
        }
        if ($want('transfer_pending')) {
            $items = $items->merge($this->transferItems($technicians));
        }
        if ($want('no_login')) {
            $items = $items->merge($this->noLoginItems($technicians));
        }

        return $items
            ->sortBy([
                fn($a, $b) => self::SEVERITY_RANK[$a['severity']] <=> self::SEVERITY_RANK[$b['severity']],
                fn($a, $b) => $b['age_minutes'] <=> $a['age_minutes'],
            ])
            ->values();
    }

    private function completionItems(Collection $techIds, Collection $byTechId, Carbon $since, callable $want): Collection
    {
        $stuckAfter = SupervisorAlertSettings::get('supervisor_alert_stuck_completion_minutes');

        return $this->repository->teamAppointments($techIds)
            ->where('updated_at', '>=', $since)
            ->where(fn($q) => $q->where('complete_v2_calling', 'like', 'failed:%')
                ->orWhere('complete_v2_calling', 'like', 'exception:%')
                ->orWhere('complete_v2_calling', 'like', 'running:%'))
            ->get(['id', 'book_id', 'tech_id', 'complete_v2_calling', 'complete_flag', 'dy_response', 'updated_at'])
            ->map(function ($appointment) use ($byTechId, $stuckAfter, $want) {
                $state = CompletionState::of($appointment);
                $at = $state['since'] ? Carbon::parse($state['since']) : $appointment->updated_at;

                if (in_array($state['state'], ['failed', 'exception'], true) && $want('failed_completion')) {
                    return $this->item('failed_completion', 'critical', $byTechId[(string) $appointment->tech_id] ?? null, $at,
                        "Completion {$state['state']} for {$appointment->book_id}",
                        $state['failure_reason'] ?? 'The completion could not be sent to DY365.',
                        ['appointment_id' => $appointment->id, 'book_id' => $appointment->book_id, 'completion_state' => $state['state']],
                        "failed_completion:{$appointment->id}:{$appointment->complete_v2_calling}");
                }

                if ($state['state'] === 'stuck' && $want('stuck_completion')) {
                    return $this->item('stuck_completion', 'high', $byTechId[(string) $appointment->tech_id] ?? null, $at,
                        "Completion stuck for {$appointment->book_id}",
                        "Sending to DY365 has been running for more than {$stuckAfter} minutes.",
                        ['appointment_id' => $appointment->id, 'book_id' => $appointment->book_id, 'completion_state' => 'stuck'],
                        "stuck_completion:{$appointment->id}:{$appointment->complete_v2_calling}");
                }

                return null;
            })
            ->filter()
            ->values();
    }

    private function amountMismatchItems(Collection $techIds, Collection $byTechId, Carbon $since): Collection
    {
        $appointments = $this->repository->teamAppointments($techIds)
            ->where('updated_at', '>=', $since)
            ->where(fn($q) => $q->whereNull('complete_v2_calling')->orWhere('complete_v2_calling', 'not like', 'done:%'))
            ->where(fn($q) => $q->whereNull('complete_flag')->orWhere('complete_flag', '!=', 1))
            ->get(['id', 'book_id', 'tech_id'])
            ->keyBy('id');

        if ($appointments->isEmpty()) {
            return collect();
        }

        return CompleteIssue::whereIn('appointment_id', $appointments->keys())
            ->where('created_at', '>=', $since)
            ->orderByDesc('id')
            ->get(['id', 'appointment_id', 'book_id', 'required_amount', 'calculated_amount', 'created_at'])
            ->unique('appointment_id')
            ->map(function ($issue) use ($appointments, $byTechId) {
                $appointment = $appointments[$issue->appointment_id];

                return $this->item('amount_mismatch', 'high', $byTechId[(string) $appointment->tech_id] ?? null, $issue->created_at,
                    "Amount mismatch on {$appointment->book_id}",
                    "Required {$issue->required_amount}, calculated {$issue->calculated_amount}.",
                    ['appointment_id' => $appointment->id, 'book_id' => $appointment->book_id,
                     'required_amount' => (float) $issue->required_amount, 'calculated_amount' => (float) $issue->calculated_amount],
                    "amount_mismatch:{$issue->id}");
            })
            ->values();
    }

    private function pendingPaymentItems(Collection $techIds, Collection $byTechId, Carbon $since): Collection
    {
        $minutes = SupervisorAlertSettings::get('supervisor_alert_pending_payment_minutes');

        return $this->repository->teamPayments($techIds)
            ->with('directAppointment:id,tech_id,book_id')
            ->where('status', 'pending')
            ->where('created_at', '>=', $since)
            ->where('created_at', '<=', now()->subMinutes($minutes))
            ->get(['id', 'direct_appointment_id', 'book_id', 'payment_type', 'reference_id', 'price', 'created_at'])
            ->map(fn($p) => $this->item('pending_payment', 'medium', $byTechId[(string) $p->directAppointment?->tech_id] ?? null, $p->created_at,
                "Payment pending on {$p->book_id}",
                "{$p->payment_type} payment {$p->reference_id} (" . (float) $p->price . ") is still pending after {$minutes} minutes.",
                ['payment_id' => $p->id, 'appointment_id' => $p->direct_appointment_id, 'book_id' => $p->book_id, 'reference_id' => $p->reference_id],
                "pending_payment:{$p->id}"))
            ->values();
    }

    private function statusMismatchItems(Collection $technicians): Collection
    {
        return $technicians
            ->filter(fn($t) => $t->dy_status !== null && TechnicianStatus::fromDynamics($t->dy_status) !== $t->status)
            ->map(fn($t) => $this->item('status_mismatch', 'medium', $t, null,
                "Status differs from DY365 for {$t->username}",
                "App status is {$t->status}; DY365 status is {$t->dy_status}.",
                ['technician_id' => $t->id, 'status' => $t->status, 'dy_status' => $t->dy_status],
                "status_mismatch:{$t->id}:{$t->status}:{$t->dy_status}"))
            ->values();
    }

    private function transferItems(Collection $technicians): Collection
    {
        $days = SupervisorAlertSettings::get('supervisor_alert_transfer_days');
        $byId = $technicians->keyBy('id');

        return DB::table('transfer_orders')
            ->whereIn('tech_id', $byId->keys())
            ->where(fn($q) => $q->whereNull('technician_status')->orWhere('technician_status', 'Drafted'))
            ->where(fn($q) => $q->where('date', '<=', now()->subDays($days))
                ->orWhere(fn($q2) => $q2->whereNull('date')->where('created_at', '<=', now()->subDays($days))))
            ->orderBy('id')
            ->limit(200)
            ->get(['id', 'transfer_id', 'tech_id', 'status', 'technician_status', 'date', 'created_at'])
            ->map(function ($t) use ($byId, $days) {
                $at = Carbon::parse($t->date ?? $t->created_at);

                return $this->item('transfer_pending', 'low', $byId[$t->tech_id] ?? null, $at,
                    "Transfer {$t->transfer_id} not confirmed",
                    "The technician has not confirmed this transfer for more than {$days} days.",
                    ['transfer_order_id' => $t->id, 'transfer_id' => $t->transfer_id, 'status' => $t->status, 'technician_status' => $t->technician_status],
                    "transfer_pending:{$t->id}");
            })
            ->values();
    }

    /** Active technicians with appointments today (local appointments table) and no sign-in or token use today. */
    private function noLoginItems(Collection $technicians): Collection
    {
        $now = now('Asia/Riyadh');

        if ($now->hour < SupervisorAlertSettings::get('supervisor_alert_no_login_after_hour')) {
            return collect();
        }

        $active = $technicians->where('status', 'active');
        $dayStart = $now->copy()->startOfDay()->setTimezone(config('app.timezone')); // stored timestamps use the app timezone

        $withAppointments = DB::table('appointments')
            ->whereIn('technician_id', $active->pluck('id'))
            ->whereDate('appointment_date', $now->toDateString())
            ->select('technician_id', DB::raw('count(*) as total'))
            ->groupBy('technician_id')
            ->pluck('total', 'technician_id');

        if ($withAppointments->isEmpty()) {
            return collect();
        }

        $seen = DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->whereIn('tokenable_id', $withAppointments->keys())
            ->where(fn($q) => $q->where('created_at', '>=', $dayStart)->orWhere('last_used_at', '>=', $dayStart))
            ->distinct()
            ->pluck('tokenable_id')
            ->all();

        return $active
            ->filter(fn($t) => isset($withAppointments[$t->id]) && ! in_array($t->id, $seen))
            ->map(fn($t) => $this->item('no_login', 'medium', $t, $now->copy()->startOfDay(),
                "{$t->username} has not signed in today",
                "{$withAppointments[$t->id]} appointment(s) scheduled today and no sign-in or app activity yet.",
                ['technician_id' => $t->id, 'appointments_today' => (int) $withAppointments[$t->id]],
                "no_login:{$t->id}:{$now->toDateString()}"))
            ->values();
    }

    private function item(string $type, string $severity, ?User $technician, ?Carbon $since, string $title, string $message, array $ref, string $dedupKey): array
    {
        return [
            'type'        => $type,
            'severity'    => $severity,
            'title'       => $title,
            'message'     => $message,
            'technician'  => $technician?->only(['id', 'username', 'tech_id', 'phone']),
            'ref'         => $ref,
            'since'       => $since?->toDateTimeString(),
            'age_minutes' => $since ? (int) $since->diffInMinutes(now()) : 0,
            'dedup_key'   => $dedupKey,
        ];
    }
}
