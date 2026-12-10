<?php

namespace App\Services\Supervisor;

use App\Models\DirectAppointment;
use App\Models\DirectAppointmentPayment;
use App\Models\TechnicianAppointmentLog;
use App\Models\TechnicianStatusChange;
use App\Models\User;
use App\Models\UserLog;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One chronological activity feed for a team technician, newest first, built from what is already recorded:
 * sign-ins (Sanctum tokens issued), the technician's own app actions (technician_appointment_logs), appointments
 * created, payments, status changes and the audit log entries about the technician.
 *
 * Only event names, short descriptions and ids are returned — never request/response payloads, log bodies,
 * OTPs or customer data.
 */
class TechnicianTimelineService
{
    public const MAX_DAYS = 90;

    public function __construct(private readonly SupervisorScope $scope) {}

    public function forTechnician(User $supervisor, int $technicianId, int $days = 14, int $limit = 200): array
    {
        $technician = $this->scope->technicianOrFail($supervisor, $technicianId);
        $from = now()->subDays(min(max($days, 1), self::MAX_DAYS));
        $techId = (string) $technician->tech_id;

        $events = collect()
            ->merge(DB::table('personal_access_tokens')
                ->where('tokenable_type', User::class)->where('tokenable_id', $technician->id)
                ->where('created_at', '>=', $from)
                ->get(['created_at'])
                ->map(fn($t) => $this->event($t->created_at, 'sign_in', 'Signed in to the app')))
            ->merge(TechnicianAppointmentLog::where(fn($q) => $q->where('user_id', $technician->id)->orWhere('tech_id', $techId))
                ->where('created_at', '>=', $from)->latest('id')->limit($limit)
                ->get(['action', 'status', 'book_id', 'created_at'])
                ->map(fn($l) => $this->event($l->created_at, 'app_action', trim("{$l->action} {$l->status}"), ['book_id' => $l->book_id])))
            ->merge(DirectAppointment::where('tech_id', $techId)->where('created_at', '>=', $from)->latest('id')->limit($limit)
                ->get(['id', 'book_id', 'status', 'created_at'])
                ->map(fn($a) => $this->event($a->created_at, 'appointment', "Appointment {$a->book_id} created", ['appointment_id' => $a->id, 'book_id' => $a->book_id, 'status' => $a->status])))
            ->merge(DirectAppointmentPayment::whereHas('directAppointment', fn($q) => $q->where('tech_id', $techId))
                ->where('created_at', '>=', $from)->latest('id')->limit($limit)
                ->get(['id', 'book_id', 'payment_type', 'price', 'status', 'created_at'])
                ->map(fn($p) => $this->event($p->created_at, 'payment', "{$p->payment_type} payment " . (float) $p->price . " ({$p->status})", ['payment_id' => $p->id, 'book_id' => $p->book_id])))
            ->merge(TechnicianStatusChange::where('technician_id', $technician->id)->where('created_at', '>=', $from)->get()
                ->map(fn($c) => $this->event($c->created_at, 'status_change',
                    "Status {$c->from_status} → {$c->to_status}" . ($c->suspended_until ? ' until ' . $c->suspended_until->toDateTimeString() : ''),
                    ['reason' => $c->reason])))
            ->merge(UserLog::where('created_at', '>=', $from)
                ->where(fn($q) => $q->where('body->technician_id', $technician->id)->orWhere('user_id', $technician->id))
                ->where('action', '!=', 'supervisor_view_otp')
                ->latest('id')->limit($limit)
                ->get(['action', 'description_en', 'created_at'])
                ->map(fn($l) => $this->event($l->created_at, 'audit', $l->description_en ?: $l->action, ['action' => $l->action])));

        return [
            'technician' => $technician->only(['id', 'username', 'tech_id', 'status', 'dy_status']),
            'from'       => $from->toDateTimeString(),
            'events'     => $events->sortByDesc('at')->take($limit)->values()->all(),
        ];
    }

    private function event($at, string $type, string $title, array $ref = []): array
    {
        return ['at' => Carbon::parse($at)->toDateTimeString(), 'type' => $type, 'title' => $title, 'ref' => $ref];
    }
}
