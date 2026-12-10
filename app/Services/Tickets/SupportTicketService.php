<?php

namespace App\Services\Tickets;

use App\Exceptions\ActionRefusedException;
use App\Exceptions\Supervisor\NotInTeamException;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Services\Logs\UserLogService;
use App\Services\Supervisor\SupervisorScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Supervisor → Support tickets (approved: supervisors create; Support / super_admin assign).
 *
 * Status workflow:
 *   open --assign--> assigned --start--> in_progress --resolve--> resolved --close--> closed (final)
 *   assigned/in_progress may be reassigned (stays / becomes assigned); resolved --reopen (supervisor)--> in_progress
 *   Support may also resolve straight from assigned, and close from resolved.
 *
 * Times: first_response_at = first reply by a Support / super_admin user; resolved_at = when it became
 * resolved (cleared on reopen); response/resolution minutes are measured from created_at.
 */
class SupportTicketService
{
    /** from => allowed targets for Support-side status changes */
    public const SUPPORT_TRANSITIONS = [
        'assigned'    => ['in_progress', 'resolved'],
        'in_progress' => ['resolved'],
        'resolved'    => ['closed', 'in_progress'],
    ];

    public function __construct(private readonly SupervisorScope $scope, private readonly UserLogService $log) {}

    // ── Supervisor side ─────────────────────────────────────────────────────────────

    public function create(User $supervisor, array $data): SupportTicket
    {
        $technicianId = null;
        $appointmentId = null;

        if (! empty($data['technician_id'])) {
            $technicianId = $this->scope->technicianOrFail($supervisor, (int) $data['technician_id'])->id;
        }

        if (! empty($data['appointment'])) {
            $appointment = $this->scope->appointmentOrFail($supervisor, (string) $data['appointment']);
            $appointmentId = $appointment->id;
            $technicianId ??= \App\Models\User::where('tech_id', $appointment->tech_id)->value('id');
        }

        $ticket = SupportTicket::create([
            'created_by'            => $supervisor->id,
            'technician_id'         => $technicianId,
            'direct_appointment_id' => $appointmentId,
            'category'              => $data['category'],
            'priority'              => $data['priority'] ?? 'normal',
            'subject'               => $data['subject'],
            'description'           => $data['description'],
            'status'                => 'open',
        ]);

        $this->audit($supervisor, 'ticket_created', 'Supervisor opened a support ticket', 'فتح تذكرة دعم', $ticket);

        return $ticket;
    }

    public function supervisorTickets(User $supervisor, array $filters): LengthAwarePaginator
    {
        return SupportTicket::with(['assignee:id,username', 'technician:id,username'])
            ->where('created_by', $supervisor->id)
            ->when(! empty($filters['status']), fn($q) => $q->where('status', $filters['status']))
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20), ['*'], 'page', (int) ($filters['page'] ?? 1));
    }

    public function supervisorTicket(User $supervisor, int $id): SupportTicket
    {
        return SupportTicket::with(['messages.user:id,username', 'assignee:id,username', 'technician:id,username', 'appointment:id,book_id'])
            ->where('created_by', $supervisor->id)->whereKey($id)->first()
            ?? throw new NotInTeamException('Ticket');
    }

    public function supervisorReply(User $supervisor, int $id, string $body): SupportTicketMessage
    {
        $ticket = $this->supervisorTicket($supervisor, $id);
        $this->assertNotClosed($ticket);

        return $ticket->messages()->create(['user_id' => $supervisor->id, 'body' => $body]);
    }

    public function supervisorClose(User $supervisor, int $id): SupportTicket
    {
        $ticket = $this->supervisorTicket($supervisor, $id);

        if ($ticket->status !== 'resolved') {
            throw new ActionRefusedException("Only a resolved ticket can be closed; this one is {$ticket->status}.", 422, ['ticket_status' => $ticket->status]);
        }

        return $this->transition($supervisor, $ticket, 'closed');
    }

    public function supervisorReopen(User $supervisor, int $id): SupportTicket
    {
        $ticket = $this->supervisorTicket($supervisor, $id);

        if ($ticket->status !== 'resolved') {
            throw new ActionRefusedException("Only a resolved ticket can be reopened; this one is {$ticket->status}.", 422, ['ticket_status' => $ticket->status]);
        }

        return $this->transition($supervisor, $ticket, 'in_progress');
    }

    // ── Support side ────────────────────────────────────────────────────────────────

    public function queue(User $agent, array $filters): LengthAwarePaginator
    {
        return SupportTicket::with(['creator:id,username', 'assignee:id,username', 'technician:id,username'])
            ->when(! empty($filters['status']), fn($q) => $q->where('status', $filters['status']))
            ->when(($filters['assigned'] ?? null) === 'me', fn($q) => $q->where('assigned_to', $agent->id))
            ->when(($filters['assigned'] ?? null) === 'unassigned', fn($q) => $q->whereNull('assigned_to'))
            ->when(! empty($filters['priority']), fn($q) => $q->where('priority', $filters['priority']))
            ->orderByRaw("FIELD(priority, 'urgent', 'high', 'normal', 'low')")
            ->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 20), ['*'], 'page', (int) ($filters['page'] ?? 1));
    }

    public function find(int $id): SupportTicket
    {
        return SupportTicket::with(['messages.user:id,username', 'creator:id,username', 'assignee:id,username', 'technician:id,username', 'appointment:id,book_id'])
            ->find($id) ?? throw new NotInTeamException('Ticket');
    }

    /** Assigns (or reassigns) to a Support / super_admin user; default the caller. */
    public function assign(User $agent, int $id, ?int $assigneeId): SupportTicket
    {
        return DB::transaction(function () use ($agent, $id, $assigneeId) {
            $ticket = SupportTicket::whereKey($id)->lockForUpdate()->first() ?? throw new NotInTeamException('Ticket');
            $this->assertNotClosed($ticket);

            if (in_array($ticket->status, ['resolved'], true)) {
                throw new ActionRefusedException('A resolved ticket cannot be reassigned; reopen it first.', 422);
            }

            $assignee = User::find($assigneeId ?? $agent->id);

            if (! $assignee || ! $assignee->hasAnyRole(['support', 'super_admin']) || $assignee->status !== 'active') {
                throw new ActionRefusedException('Tickets can only be assigned to an active Support or super admin user.', 422);
            }

            $ticket->update([
                'assigned_to' => $assignee->id,
                'assigned_at' => now(),
                'status'      => $ticket->status === 'open' ? 'assigned' : $ticket->status,
            ]);

            $this->audit($agent, 'ticket_assigned', 'Support ticket assigned', 'إسناد تذكرة دعم', $ticket, ['assigned_to' => $assignee->id]);

            return $ticket->fresh();
        });
    }

    public function supportStatus(User $agent, int $id, string $status): SupportTicket
    {
        $ticket = SupportTicket::find($id) ?? throw new NotInTeamException('Ticket');
        $allowed = self::SUPPORT_TRANSITIONS[$ticket->status] ?? [];

        if (! in_array($status, $allowed, true)) {
            throw new ActionRefusedException(
                "A ticket cannot go from {$ticket->status} to {$status}." . ($ticket->status === 'open' ? ' Assign it first.' : ''),
                422,
                ['ticket_status' => $ticket->status, 'allowed' => $allowed]
            );
        }

        return $this->transition($agent, $ticket, $status);
    }

    public function supportReply(User $agent, int $id, string $body): SupportTicketMessage
    {
        return DB::transaction(function () use ($agent, $id, $body) {
            $ticket = SupportTicket::whereKey($id)->lockForUpdate()->first() ?? throw new NotInTeamException('Ticket');
            $this->assertNotClosed($ticket);

            $message = $ticket->messages()->create(['user_id' => $agent->id, 'body' => $body]);

            if ($ticket->first_response_at === null) {
                $ticket->update(['first_response_at' => now()]);
            }

            return $message;
        });
    }

    /** Averages over tickets created in the last $days (minutes). */
    public function metrics(int $days = 30): array
    {
        $tickets = SupportTicket::where('created_at', '>=', now()->subDays($days))->get();
        $first = $tickets->map->firstResponseMinutes()->filter(fn($v) => $v !== null);
        $resolution = $tickets->map->resolutionMinutes()->filter(fn($v) => $v !== null);

        return [
            'days'                        => $days,
            'tickets'                     => $tickets->count(),
            'by_status'                   => $tickets->countBy('status')->all(),
            'avg_first_response_minutes'  => $first->isNotEmpty() ? (int) round($first->avg()) : null,
            'avg_resolution_minutes'      => $resolution->isNotEmpty() ? (int) round($resolution->avg()) : null,
            'awaiting_first_response'     => $tickets->whereNull('first_response_at')->whereNotIn('status', ['resolved', 'closed'])->count(),
        ];
    }

    public function present(SupportTicket $t, bool $withMessages = false): array
    {
        $out = [
            'id'                      => $t->id,
            'subject'                 => $t->subject,
            'description'             => $t->description,
            'category'                => $t->category,
            'priority'                => $t->priority,
            'status'                  => $t->status,
            'technician'              => $t->technician?->only(['id', 'username']),
            'appointment'             => $t->appointment?->only(['id', 'book_id']),
            'created_by'              => $t->creator?->only(['id', 'username']) ?? ['id' => $t->created_by],
            'assigned_to'             => $t->assignee?->only(['id', 'username']),
            'created_at'              => $t->created_at?->toDateTimeString(),
            'assigned_at'             => $t->assigned_at?->toDateTimeString(),
            'first_response_at'       => $t->first_response_at?->toDateTimeString(),
            'resolved_at'             => $t->resolved_at?->toDateTimeString(),
            'closed_at'               => $t->closed_at?->toDateTimeString(),
            'first_response_minutes'  => $t->firstResponseMinutes(),
            'resolution_minutes'      => $t->resolutionMinutes(),
        ];

        if ($withMessages) {
            $out['messages'] = $t->messages->map(fn($m) => [
                'id' => $m->id, 'body' => $m->body, 'user' => $m->user?->only(['id', 'username']),
                'created_at' => $m->created_at?->toDateTimeString(),
            ])->values()->all();
        }

        return $out;
    }

    private function transition(User $actor, SupportTicket $ticket, string $status): SupportTicket
    {
        $from = $ticket->status;
        $changes = ['status' => $status];

        if ($status === 'resolved') {
            $changes['resolved_at'] = now();
        } elseif ($status === 'closed') {
            $changes['closed_at'] = now();
        } elseif ($status === 'in_progress' && $from === 'resolved') {
            $changes['resolved_at'] = null; // reopened: resolution time restarts
        }

        $ticket->update($changes);
        $this->audit($actor, 'ticket_status', "Support ticket {$from} → {$status}", 'تغيير حالة تذكرة الدعم', $ticket, ['from' => $from, 'to' => $status]);

        return $ticket->fresh();
    }

    private function assertNotClosed(SupportTicket $ticket): void
    {
        if ($ticket->status === 'closed') {
            throw new ActionRefusedException('This ticket is closed.', 422, ['ticket_status' => 'closed']);
        }
    }

    private function audit(User $actor, string $action, string $en, string $ar, SupportTicket $ticket, array $extra = []): void
    {
        $this->log->create($action, $en, $ar, ['ticket_id' => $ticket->id, 'status' => $ticket->status] + $extra, $actor->id);
    }
}
