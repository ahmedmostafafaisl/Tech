<?php

namespace App\Http\Controllers\Api\Support;

use App\Http\Controllers\Controller;
use App\Models\AppointmentTransaction;
use App\Models\DirectAppointment;
use App\Repositories\Interfaces\DashboardRepositoryInterface;
use App\Services\Direct_appointment\DirectAppointmentService;
use App\Services\Logs\UserLogService;
use App\Services\Payment\PaymentCompletionDispatcher;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Support panel — direct appointments (routes/support.php, role: support | super_admin).
 * Every change is written to user_logs (UserLogService), with the values before and after.
 */
class SupportDirectAppointmentController extends Controller
{
    /** Appointment fields Support may edit. The dy_* request/response logs are read-only. */
    private const EDITABLE = [
        'sales_order_id', 'book_id', 'related_book_id', 'tech_id', 'customer_id', 'customer_phone',
        'order_type', 'installment_status', 'status', 'complete_flag', 'complete_v2_calling', 'notes',
        'total_price', 'discount', 'required_amount', 'collect', 'total_amount_sum', 'dy_required_amount',
        'used_balance', 'total_used_balance', 'used_balance_applied', 'paid_amount', 'applied_paid_amount',
        'overpaid_amount',
    ];

    private const RELATIONS = ['technician', 'payments', 'lines', 'attachments', 'completeForm'];

    public function __construct(private readonly UserLogService $userLog) {}

    /**
     * GET /support/direct-appointments
     * Filters: search (book_id, sales_order_id, customer phone/id, tech id, payment reference_id / payment_id),
     * book_id, sales_order_id, tech_id, status, complete_flag, payment_type, payment_status,
     * from_date / to_date (created_at, Y-m-d). Paging: page (or currentPage), per_page (max 100).
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search'         => 'nullable|string|max:100',
            'book_id'        => 'nullable|string',
            'sales_order_id' => 'nullable|string',
            'tech_id'        => 'nullable|string',
            'status'         => 'nullable|string',
            'complete_flag'  => 'nullable|in:0,1',
            'payment_type'   => 'nullable|string',
            'payment_status' => 'nullable|string',
            'from_date'      => 'nullable|date_format:Y-m-d',
            'to_date'        => 'nullable|date_format:Y-m-d|after_or_equal:from_date',
            'page'           => 'nullable|integer|min:1',
            'currentPage'    => 'nullable|integer|min:1',
            'per_page'       => 'nullable|integer|min:1|max:100',
        ]);

        $query = DirectAppointment::query()->with(self::RELATIONS);

        if ($request->filled('search')) {
            $term = trim($request->search);

            $query->where(function ($q) use ($term) {
                $q->where('book_id', 'like', "%{$term}%")
                    ->orWhere('sales_order_id', 'like', "%{$term}%")
                    ->orWhere('customer_phone', 'like', "%{$term}%")
                    ->orWhere('customer_id', $term)
                    ->orWhere('tech_id', $term)
                    ->orWhereHas('payments', fn($p) => $p->where('reference_id', $term)->orWhere('payment_id', $term));
            });
        }

        foreach (['book_id', 'sales_order_id', 'tech_id', 'status', 'complete_flag'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, $request->input($field));
            }
        }

        if ($request->filled('payment_type') || $request->filled('payment_status')) {
            $query->whereHas('payments', function ($p) use ($request) {
                if ($request->filled('payment_type')) {
                    $p->where('payment_type', $request->payment_type);
                }
                if ($request->filled('payment_status')) {
                    $p->where('status', $request->payment_status);
                }
            });
        }

        if ($request->filled('from_date')) {
            $query->where('created_at', '>=', Carbon::parse($request->from_date)->startOfDay());
        }

        if ($request->filled('to_date')) {
            $query->where('created_at', '<=', Carbon::parse($request->to_date)->endOfDay());
        }

        $perPage = (int) ($request->input('per_page') ?: 20);
        $page = (int) ($request->input('page') ?: $request->input('currentPage') ?: 1);

        $paginator = $query->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'status' => true,
            'data' => [
                'items' => $paginator->items(),
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'total_pages'  => $paginator->lastPage(),
                    'per_page'     => $paginator->perPage(),
                    'total_items'  => $paginator->total(),
                ],
            ],
        ]);
    }

    /**
     * GET /support/direct-appointments/{id}
     * The appointment with technician, payments, lines, attachments, completion form, the transaction lines
     * (with serials) and the live DY365 appointment (null if DY365 doesn't answer).
     */
    public function show(int $id, DashboardRepositoryInterface $dashboardRepo): JsonResponse
    {
        $appointment = DirectAppointment::with(self::RELATIONS)->find($id);

        if (! $appointment) {
            return response()->json(['status' => false, 'message' => 'Direct appointment not found.'], 404);
        }

        $transaction = AppointmentTransaction::with('lines.serials')
            ->where('book_id', $appointment->book_id)
            ->latest()
            ->first();

        // Same live DY365 lookup the dashboard view uses, taken from its own result.
        $dashboardView = $dashboardRepo->getSingleDirectAppointment($id);

        return response()->json([
            'status' => true,
            'data' => array_merge($appointment->toArray(), [
                'transaction_lines' => $transaction?->lines ?? [],
                'dy_appointment'    => $dashboardView?->getAttribute('dy_appointment'),
            ]),
        ]);
    }

    /** PUT /support/direct-appointments/{id} — partial update of the fields in EDITABLE. */
    public function update(Request $request, int $id): JsonResponse
    {
        $appointment = DirectAppointment::find($id);

        if (! $appointment) {
            return response()->json(['status' => false, 'message' => 'Direct appointment not found.'], 404);
        }

        $validated = $request->validate([
            'sales_order_id'       => 'sometimes|nullable|string|max:255',
            'book_id'              => 'sometimes|nullable|string|max:255',
            'related_book_id'      => 'sometimes|nullable|string|max:255',
            'tech_id'              => 'sometimes|nullable|string|max:255',
            'customer_id'          => 'sometimes|nullable|string|max:255',
            'customer_phone'       => 'sometimes|nullable|string|max:50',
            'order_type'           => 'sometimes|nullable|string|max:255',
            'installment_status'   => 'sometimes|nullable|string|max:255',
            'status'               => 'sometimes|nullable|string|max:50',
            'complete_flag'        => 'sometimes|integer|in:0,1',
            'complete_v2_calling'  => 'sometimes|nullable|string|max:255',
            'notes'                => 'sometimes|nullable|string',
            'total_price'          => 'sometimes|nullable|numeric|min:0',
            'discount'             => 'sometimes|nullable|numeric|min:0',
            'required_amount'      => 'sometimes|nullable|numeric|min:0',
            'collect'              => 'sometimes|nullable|numeric',
            'total_amount_sum'     => 'sometimes|nullable|numeric|min:0',
            'dy_required_amount'   => 'sometimes|nullable|numeric|min:0',
            'used_balance'         => 'sometimes|nullable|numeric|min:0',
            'total_used_balance'   => 'sometimes|nullable|numeric|min:0',
            'used_balance_applied' => 'sometimes|nullable|numeric|min:0',
            'paid_amount'          => 'sometimes|nullable|numeric|min:0',
            'applied_paid_amount'  => 'sometimes|nullable|numeric|min:0',
            'overpaid_amount'      => 'sometimes|nullable|numeric|min:0',
        ]);

        $changes = array_intersect_key($validated, array_flip(self::EDITABLE));

        if ($changes === []) {
            return response()->json(['status' => false, 'message' => 'Nothing to update.'], 422);
        }

        $before = $appointment->only(array_keys($changes));
        $appointment->update($changes);

        $this->log('support_update_direct_appointment', 'Support edited a direct appointment', 'تعديل موعد مباشر من الدعم', [
            'appointment_id' => $appointment->id,
            'book_id' => $appointment->book_id,
            'before' => $before,
            'after' => $appointment->only(array_keys($changes)),
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Direct appointment updated.',
            'data' => $appointment->fresh(self::RELATIONS),
        ]);
    }

    /**
     * POST /support/direct-appointments/{id}/resend-completion
     * Clears the completion markers and sends the appointment to DY365 again — the same service the dashboard's
     * "send for completion" uses, so every eligibility check and the cooldown still apply.
     */
    public function resendCompletion(int $id, DirectAppointmentService $service): JsonResponse
    {
        $appointment = DirectAppointment::find($id);

        if (! $appointment) {
            return response()->json(['status' => false, 'message' => 'Direct appointment not found.'], 404);
        }

        $result = $service->sendForCompletion((string) $appointment->book_id, (string) $appointment->sales_order_id);

        $this->log('support_resend_completion', 'Support re-sent a direct appointment for completion', 'إعادة إرسال الموعد المباشر للإكمال من الدعم', [
            'appointment_id' => $appointment->id,
            'book_id' => $appointment->book_id,
        ], $result);

        return response()->json($result, ($result['status'] ?? false) ? 200 : 422);
    }

    /** Markers that mean "stopped, can be retried" — cleared by unblock(). */
    private const RETRYABLE_MARKERS = ['blocked:', 'failed:', 'exception:', 'stopped:'];

    /** A running: marker newer than this is treated as a send still in progress. */
    private const RUNNING_STALE_MINUTES = 10;

    /**
     * POST /support/direct-appointments/{id}/unblock { clear_cooldown?, force? }
     * Clears a blocked / failed / exception / stopped completion marker, or a running: marker older than
     * RUNNING_STALE_MINUTES (a recent one is a send still in progress — the final step re-stamps running: while
     * it waits — so it needs "force": true). A done: marker (already in DY365) is never cleared here; use
     * resend-completion for that. With "clear_cooldown": true it also lets this appointment skip the
     * technician cooldown (see clearCooldown()). Nothing is sent to DY365 by this call.
     */
    public function unblock(Request $request, int $id): JsonResponse
    {
        $request->validate(['clear_cooldown' => 'sometimes|boolean', 'force' => 'sometimes|boolean']);

        $appointment = DirectAppointment::find($id);

        if (! $appointment) {
            return response()->json(['status' => false, 'message' => 'Direct appointment not found.'], 404);
        }

        $marker = (string) $appointment->complete_v2_calling;

        if (str_starts_with($marker, 'done:')) {
            return response()->json([
                'status' => false,
                'message' => 'This appointment was already sent to DY365 (done). Use resend-completion to send it again.',
                'marker' => $marker,
            ], 409);
        }

        if (str_starts_with($marker, 'running:') && ! $request->boolean('force')) {
            try {
                $startedAt = Carbon::parse(substr($marker, strlen('running:')));
            } catch (\Throwable) {
                $startedAt = null;
            }

            if ($startedAt && $startedAt->diffInMinutes(now()) < self::RUNNING_STALE_MINUTES) {
                return response()->json([
                    'status' => false,
                    'message' => 'A send to DY365 started ' . $startedAt->diffForHumans() . ' and may still be running. Send "force": true to clear it anyway.',
                    'marker' => $marker,
                ], 409);
            }
        }

        $clearable = $marker === ''
            || str_starts_with($marker, 'running:')
            || collect(self::RETRYABLE_MARKERS)->contains(fn($m) => str_starts_with($marker, $m));

        if (! $clearable) {
            return response()->json(['status' => false, 'message' => "Unknown completion marker '{$marker}' — not changed.", 'marker' => $marker], 409);
        }

        if ($marker !== '') {
            $appointment->update(['complete_v2_calling' => null, 'complete_flag' => 0]);
        }

        $overrideUntil = $request->boolean('clear_cooldown')
            ? \App\Services\Payment\TechnicianSendCooldown::allowOnce((string) $appointment->book_id)
            : null;

        $this->log('support_unblock_completion', 'Support cleared a completion marker', 'إلغاء إيقاف الإكمال من الدعم', [
            'appointment_id' => $appointment->id,
            'book_id' => $appointment->book_id,
            'previous_marker' => $marker ?: null,
            'cooldown_override_until' => $overrideUntil?->format('Y-m-d H:i:s'),
            'forced' => $request->boolean('force'),
        ]);

        return response()->json([
            'status' => true,
            'message' => $marker === '' ? 'No completion marker to clear.' : 'Completion marker cleared — the appointment can be sent again.',
            'data' => [
                'previous_marker' => $marker ?: null,
                'cooldown_override_until' => $overrideUntil?->format('Y-m-d H:i:s'),
            ],
        ]);
    }

    /**
     * POST /support/direct-appointments/{id}/clear-cooldown
     * Lets this one appointment skip its technician's cooldown (appointment_cooldown_minutes) for the next
     * TechnicianSendCooldown::OVERRIDE_MINUTES — every check honours it: complete-appointment,
     * store-attachments, form submit, dashboard / Support resend, the retry job and the final sender. The
     * technician's other appointments still wait as usual.
     */
    public function clearCooldown(int $id): JsonResponse
    {
        $appointment = DirectAppointment::find($id);

        if (! $appointment) {
            return response()->json(['status' => false, 'message' => 'Direct appointment not found.'], 404);
        }

        $until = \App\Services\Payment\TechnicianSendCooldown::allowOnce((string) $appointment->book_id);

        $this->log('support_clear_cooldown', 'Support cleared the cooldown for an appointment', 'إلغاء مهلة الفني لموعد من الدعم', [
            'appointment_id' => $appointment->id,
            'book_id' => $appointment->book_id,
            'tech_id' => $appointment->tech_id,
            'until' => $until->format('Y-m-d H:i:s'),
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Cooldown cleared for this appointment.',
            'data' => ['until' => $until->format('Y-m-d H:i:s')],
        ]);
    }

    /**
     * POST /support/direct-appointments/{id}/resend-attachments { rebuild? }
     * Sends the appointment's attachments to DY365 again (in the background). Reuses the stored attachment
     * body; "rebuild": true builds it again from the latest completion form first.
     */
    public function resendAttachments(Request $request, int $id, \App\Services\Dynamics\DynamicsAttachmentPayloadService $attachments): JsonResponse
    {
        $request->validate(['rebuild' => 'sometimes|boolean']);

        $appointment = DirectAppointment::find($id);

        if (! $appointment) {
            return response()->json(['status' => false, 'message' => 'Direct appointment not found.'], 404);
        }

        if ($appointment->dy_attachment_status === 'sending') {
            return response()->json(['status' => false, 'message' => 'Attachments are being sent right now.'], 409);
        }

        // The background command skips an appointment marked done; a resend must be able to send it again.
        if ($appointment->dy_attachment_status === 'done') {
            $appointment->update(['dy_attachment_status' => 'queued']);
        }

        try {
            $payload = $request->boolean('rebuild')
                ? $attachments->rebuildAndQueueFromCompleteForm($appointment->fresh())
                : $attachments->resendByAppointment($appointment->fresh());
        } catch (\Throwable $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        $this->log('support_resend_attachments', 'Support re-sent attachments to DY365', 'إعادة إرسال المرفقات من الدعم', [
            'appointment_id' => $appointment->id,
            'book_id' => $appointment->book_id,
            'rebuild' => $request->boolean('rebuild'),
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Attachments queued for DY365.',
            'data' => ['dy_attachment_status' => 'queued', 'payload' => $payload],
        ]);
    }

    /**
     * POST /support/direct-appointments/{id}/resend-invoice { phone? }
     * Sends the invoice to the customer again by WhatsApp — the same job /invoice/send-link starts. phone
     * defaults to the appointment's customer phone.
     */
    public function resendInvoice(Request $request, int $id): JsonResponse
    {
        $request->validate(['phone' => 'nullable|string|max:50']);

        $appointment = DirectAppointment::find($id);

        if (! $appointment) {
            return response()->json(['status' => false, 'message' => 'Direct appointment not found.'], 404);
        }

        $phone = $request->input('phone') ?: $appointment->customer_phone;

        if (! $phone) {
            return response()->json(['status' => false, 'message' => 'No phone on the appointment — send "phone".'], 422);
        }

        if (! \App\Models\Setting::isActive('new_invoice_whatsapp_active', true)) {
            return response()->json(['status' => false, 'message' => 'Sending invoices via WhatsApp is currently disabled (new_invoice_whatsapp_active).'], 503);
        }

        \App\Jobs\SendInvoiceWhatsAppMessageJob::dispatch((string) $appointment->book_id, (string) $phone);

        $this->log('support_resend_invoice', 'Support re-sent an invoice', 'إعادة إرسال الفاتورة من الدعم', [
            'appointment_id' => $appointment->id,
            'book_id' => $appointment->book_id,
            'phone' => $phone,
        ]);

        return response()->json(['status' => true, 'message' => 'Invoice queued for WhatsApp.', 'data' => ['phone' => $phone]], 202);
    }

    /**
     * GET /support/direct-appointments/{id}/logs
     * Everything recorded about this appointment: who changed what (user_logs), the technician's actions on
     * it (technician_appointment_logs), the requests/responses exchanged with DY365 for completion and
     * attachments, and the amount-mismatch issues.
     */
    public function logs(Request $request, int $id): JsonResponse
    {
        $request->validate(['limit' => 'nullable|integer|min:1|max:500']);
        $limit = (int) ($request->input('limit') ?: 100);

        $appointment = DirectAppointment::find($id);

        if (! $appointment) {
            return response()->json(['status' => false, 'message' => 'Direct appointment not found.'], 404);
        }

        $bookId = (string) $appointment->book_id;

        $userLogs = \App\Models\UserLog::with('user:id,username,email')
            // body is a JSON column (MySQL normalises its formatting), so match by JSON path, not text.
            ->where(function ($q) use ($appointment, $bookId) {
                $q->where('body->book_id', $bookId)
                    ->orWhere('body->appointment_id', $appointment->id);

                if ($appointment->sales_order_id) {
                    $q->orWhere('body->sales_order_id', $appointment->sales_order_id);
                }
            })
            ->latest('id')->limit($limit)->get();

        $technicianLogs = \App\Models\TechnicianAppointmentLog::where('book_id', $bookId)
            ->latest('id')->limit($limit)->get();

        $completeIssues = \App\Models\CompleteIssue::where('book_id', $bookId)
            ->orWhere('appointment_id', $appointment->id)
            ->latest('id')->limit($limit)->get();

        $decode = fn($v) => is_string($v) ? (json_decode($v, true) ?? $v) : $v;

        return response()->json([
            'status' => true,
            'data' => [
                'book_id' => $bookId,
                'user_logs' => $userLogs,
                'technician_logs' => $technicianLogs,
                'dy365' => [
                    'completion' => [
                        'marker'   => $appointment->complete_v2_calling,
                        'request'  => $decode($appointment->dy_body),
                        'response' => $decode($appointment->dy_response),
                    ],
                    'attachments' => [
                        'status'   => $appointment->dy_attachment_status,
                        'request'  => $decode($appointment->dy_attachment_body),
                        'response' => $decode($appointment->dy_attachment_response),
                    ],
                    'amount_issues' => $completeIssues,
                ],
            ],
        ]);
    }

    /**
     * GET /support/direct-appointments/{id}/eligibility
     * Dry run of the completion pre-check: shows whether the appointment can be sent to DY365 and, if not, why
     * (amount_mismatch, cooldown_active, insufficient_stock, ...). Sends nothing and changes nothing.
     */
    public function eligibility(int $id, PaymentCompletionDispatcher $dispatcher): JsonResponse
    {
        $appointment = DirectAppointment::find($id);

        if (! $appointment) {
            return response()->json(['status' => false, 'message' => 'Direct appointment not found.'], 404);
        }

        $check = $dispatcher->preCheck($appointment);

        return response()->json([
            'status' => true,
            'data' => [
                'eligible' => (bool) ($check['ok'] ?? false),
                'message'  => ($check['ok'] ?? false) ? null : \App\Services\Payment\AppointmentEligibilityMessage::for($check['reason'] ?? null),
            ] + $check,
        ]);
    }

    /**
     * DELETE /support/direct-appointments/{id}
     * Deletes the appointment with its payments, lines, attachments and completion form, in one transaction.
     * Refused (409) for an appointment already completed in DY365 or with a paid payment unless "force": true
     * is sent — those records are the only local trace of real money and of what DY365 received. The full
     * record is written to the log and to user_logs before deletion, so it can be restored by hand.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $request->validate(['force' => 'sometimes|boolean']);

        $appointment = DirectAppointment::with(self::RELATIONS)->find($id);

        if (! $appointment) {
            return response()->json(['status' => false, 'message' => 'Direct appointment not found.'], 404);
        }

        $completed = (int) $appointment->complete_flag === 1;
        $hasPaid = $appointment->payments->contains(fn($p) => $p->status === 'paid');

        if (($completed || $hasPaid) && ! $request->boolean('force')) {
            return response()->json([
                'status' => false,
                'message' => 'This appointment is completed in DY365 or has a paid payment. Send "force": true to delete it anyway.',
                'completed_in_dy' => $completed,
                'has_paid_payment' => $hasPaid,
            ], 409);
        }

        $snapshot = $appointment->toArray();

        DB::transaction(function () use ($appointment) {
            $appointment->payments()->delete();
            $appointment->lines()->delete();
            $appointment->attachments()->delete();
            $appointment->completeForm()?->delete();
            $appointment->delete();
        });

        Log::warning('Support deleted a direct appointment', ['by_user_id' => Auth::id(), 'snapshot' => $snapshot]);

        $this->log('support_delete_direct_appointment', 'Support deleted a direct appointment', 'حذف موعد مباشر من الدعم', [
            'appointment_id' => $id,
            'book_id' => $snapshot['book_id'] ?? null,
            'forced' => $request->boolean('force'),
            'snapshot' => $snapshot,
        ]);

        return response()->json(['status' => true, 'message' => 'Direct appointment deleted.']);
    }

    private function log(string $action, string $en, string $ar, array $body, array $response = []): void
    {
        try {
            $this->userLog->create(action: $action, descriptionEn: $en, descriptionAr: $ar, body: $body, userId: Auth::id(), response: $response);
        } catch (\Throwable $e) {
            Log::warning('Support action could not be written to user_logs', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }
}
