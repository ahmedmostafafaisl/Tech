<?php

namespace App\Services\Supervisor;

use App\Exceptions\ActionRefusedException;
use App\Models\CompleteIssue;
use App\Models\DirectAppointment;
use App\Models\User;
use App\Repositories\Interfaces\SupervisorRepositoryInterface;
use App\Services\Direct_appointment\DirectAppointmentService;
use App\Services\Support\AppointmentResendService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

/**
 * Supervisor panel — direct appointments of the team: list, view, diagnostics and the safe actions (retry a
 * technical completion failure, resend attachments, resend invoice). All business steps are the existing ones
 * (PaymentCompletionDispatcher via DirectAppointmentService, AppointmentResendService); this class only adds
 * team ownership, the supervisor-specific limits and the audit trail. Cooldown is not exposed or changed.
 */
class SupervisorAppointmentService
{
    public function __construct(
        private readonly SupervisorScope $scope,
        private readonly SupervisorRepositoryInterface $repository,
        private readonly SupervisorEligibility $eligibility,
        private readonly SupervisorAudit $audit,
    ) {}

    public function paginate(User $supervisor, array $filters): LengthAwarePaginator
    {
        $techIds = $this->scope->techIdsFor($supervisor, isset($filters['technician_id']) ? (int) $filters['technician_id'] : null);
        $query = $this->repository->teamAppointments($techIds);

        if (! empty($filters['search'])) {
            $term = trim($filters['search']);
            $query->where(fn($q) => $q->where('book_id', 'like', "%{$term}%")
                ->orWhere('sales_order_id', 'like', "%{$term}%")
                ->orWhere('customer_phone', 'like', "%{$term}%")
                ->orWhere('customer_id', $term));
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['from_date'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['from_date'])->startOfDay());
        }

        if (! empty($filters['to_date'])) {
            $query->where('created_at', '<=', Carbon::parse($filters['to_date'])->endOfDay());
        }

        $paginator = $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20), ['*'], 'page', (int) ($filters['page'] ?? 1));

        // Columns only: related_appointment queries the lines per row (it is in the single view).
        $paginator->getCollection()->each->setAppends([]);

        return $paginator;
    }

    public function show(User $supervisor, string $key): DirectAppointment
    {
        return $this->scope->appointmentOrFail($supervisor, $key, ['payments', 'lines']);
    }

    /** Everything a supervisor needs to tell a technician what is wrong. Reads only (asks DY365 for the check). */
    public function diagnose(User $supervisor, string $key): array
    {
        $appointment = $this->scope->appointmentOrFail($supervisor, $key, ['payments', 'technician:id,username,tech_id,phone']);
        $completion = CompletionState::of($appointment);

        $eligibility = null;
        if ($completion['state'] !== 'done') {
            try {
                // As a retry would face it: an old failure marker is not itself a reason to refuse.
                $eligibility = $this->eligibility->check(
                    $appointment,
                    in_array($completion['state'], ['failed', 'exception', 'blocked', 'stopped'], true)
                );
            } catch (\Throwable $e) {
                $eligibility = ['eligible' => false, 'reason' => 'check_unavailable', 'message' => 'The eligibility check could not reach DY365. Try again shortly.'];
            }
        }

        $completion['can_retry'] = in_array($completion['state'], CompletionState::RETRYABLE, true)
            && ($eligibility['eligible'] ?? false);

        return [
            'appointment' => [
                'id'             => $appointment->id,
                'book_id'        => $appointment->book_id,
                'sales_order_id' => $appointment->sales_order_id,
                'status'         => $appointment->status,
                'order_type'     => $appointment->order_type,
                'created_at'     => $appointment->created_at?->toDateTimeString(),
                'technician'     => $appointment->technician?->only(['id', 'username', 'tech_id', 'phone']),
            ],
            'completion'  => $completion,
            'eligibility' => $eligibility,
            'payments'    => $appointment->payments->map(fn($p) => [
                'id'             => $p->id,
                'payment_type'   => $p->payment_type,
                'reference_id'   => $p->reference_id,
                'payment_id'     => $p->payment_id,
                'price'          => (float) $p->price,
                'status'         => $p->status,
                'failure_reason' => $p->status === 'failed' ? ($p->verification_note ?: null) : null,
                'note'           => $p->verification_note,
                'can_sync'       => $p->status === 'pending',
                'created_at'     => $p->created_at?->toDateTimeString(),
            ])->values(),
            'amount_issues' => CompleteIssue::where('appointment_id', $appointment->id)
                ->orWhere('book_id', $appointment->book_id)
                ->latest('id')->limit(10)
                ->get(['id', 'required_amount', 'calculated_amount', 'error_message', 'created_at']),
            'attachments' => [
                'status'         => $appointment->dy_attachment_status,
                'failure_reason' => $appointment->dy_attachment_status === 'failed'
                    ? CompletionState::reasonFromResponse($appointment->dy_attachment_response)
                    : null,
            ],
        ];
    }

    /**
     * Re-sends a completion that failed for a technical reason (failed / exception only). The full eligibility
     * check runs first — including the cooldown, which a supervisor cannot bypass — and then the existing
     * DirectAppointmentService::sendForCompletion does the send (which runs the same checks again).
     */
    public function retryCompletion(User $supervisor, string $key): array
    {
        $appointment = $this->scope->appointmentOrFail($supervisor, $key);

        return $this->locked("supervisor_retry_completion:{$appointment->id}", function () use ($supervisor, $appointment) {
            $appointment->refresh();
            $state = CompletionState::of($appointment)['state'];

            if (! in_array($state, CompletionState::RETRYABLE, true)) {
                throw new ActionRefusedException(
                    "Only a completion that failed for a technical reason (failed or exception) can be retried; this one is {$state}.",
                    422,
                    ['completion_state' => $state]
                );
            }

            $check = $this->eligibility->check($appointment, true);

            if (! $check['eligible']) {
                $this->audit->record($supervisor, 'retry_completion_refused', 'Supervisor retry refused by eligibility check', 'رفض إعادة المحاولة بسبب فحص الأهلية', [
                    'appointment_id' => $appointment->id, 'book_id' => $appointment->book_id, 'reason' => $check['reason'],
                ]);

                throw new ActionRefusedException($check['message'] ?? 'Not eligible.', 422, ['eligibility' => $check]);
            }

            $result = app(DirectAppointmentService::class)
                ->sendForCompletion((string) $appointment->book_id, (string) $appointment->sales_order_id);

            $sanitized = [
                'status'  => (bool) ($result['status'] ?? false),
                'message' => $result['message'] ?? null,
            ];

            if (! $sanitized['status']) {
                $sanitized['eligibility'] = SupervisorEligibility::sanitize(($result['result'] ?? []) + ['reason' => $result['reason'] ?? null]);
            }

            $this->audit->record($supervisor, 'retry_completion', 'Supervisor retried a failed completion', 'إعادة محاولة إكمال فاشل من المشرف', [
                'appointment_id' => $appointment->id,
                'book_id'        => $appointment->book_id,
                'previous_state' => $state,
                'ok'             => $sanitized['status'],
                'reason'         => $sanitized['eligibility']['reason'] ?? null,
            ]);

            return $sanitized;
        });
    }

    public function resendAttachments(User $supervisor, string $key): array
    {
        $appointment = $this->scope->appointmentOrFail($supervisor, $key);

        // Supervisors resend what is stored; rebuilding from the completion form stays with Support.
        app(AppointmentResendService::class)->resendAttachments($appointment, false);

        $this->audit->record($supervisor, 'resend_attachments', 'Supervisor re-sent attachments to DY365', 'إعادة إرسال المرفقات من المشرف', [
            'appointment_id' => $appointment->id, 'book_id' => $appointment->book_id,
        ]);

        return ['dy_attachment_status' => 'queued'];
    }

    /** Always to the appointment's own customer phone — a supervisor cannot send an invoice anywhere else. */
    public function resendInvoice(User $supervisor, string $key): array
    {
        $appointment = $this->scope->appointmentOrFail($supervisor, $key);
        $phone = trim((string) $appointment->customer_phone);

        if ($phone === '') {
            throw new ActionRefusedException('This appointment has no customer phone. Ask Support to resend the invoice.', 422);
        }

        app(AppointmentResendService::class)->resendInvoice($appointment, $phone);

        $this->audit->record($supervisor, 'resend_invoice', 'Supervisor re-sent an invoice', 'إعادة إرسال الفاتورة من المشرف', [
            'appointment_id' => $appointment->id, 'book_id' => $appointment->book_id,
        ]);

        return ['sent_to' => 'customer_phone_on_appointment'];
    }

    private function locked(string $key, callable $callback): mixed
    {
        $lock = Cache::lock($key, 120);

        if (! $lock->get()) {
            throw new ActionRefusedException('This action is already running for this appointment. Try again in a moment.', 429);
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }
}
