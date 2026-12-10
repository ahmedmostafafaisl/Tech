<?php

namespace App\Http\Controllers\Api\Supervisor;

use App\Http\Controllers\Api\Payment\PaymentSyncController;
use App\Http\Controllers\Controller;
use App\Models\DirectAppointmentPayment;
use App\Services\Supervisor\SupervisorTeam;
use App\Services\Logs\UserLogService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Supervisor panel — direct appointment payments of the supervisor's own team.
 *
 *   GET  /api/supervisor/payments              list / search (reference_id, payment_id, book_id, sales order)
 *   GET  /api/supervisor/payments/{id}         one payment with its appointment
 *   POST /api/supervisor/payments/{id}/sync    re-check a PENDING payment with its gateway
 *
 * A payment belongs to the team when its appointment's tech_id is one of the team's technicians. The sync
 * is the same one as POST /integration/payments/sync (PaymentSyncController::syncPayment), with the gateway
 * chosen from the payment_type saved on the row; supervisors cannot attach a gateway id.
 */
class SupervisorPaymentController extends Controller
{
    private const STATUSES = ['pending', 'paid', 'failed', 'reversed', 'refunded'];

    public function __construct(private readonly UserLogService $userLog) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search'        => 'nullable|string|max:255',
            'reference_id'  => 'nullable|string|max:255',
            'status'        => 'nullable|in:' . implode(',', self::STATUSES),
            'payment_type'  => 'nullable|string|max:50',
            'technician_id' => 'nullable|integer',
            'from_date'     => 'nullable|date_format:Y-m-d',
            'to_date'       => 'nullable|date_format:Y-m-d|after_or_equal:from_date',
            'page'          => 'nullable|integer|min:1',
            'per_page'      => 'nullable|integer|min:1|max:100',
        ]);

        $techIds = $this->techIds($request);

        if ($techIds === null) {
            return response()->json(['status' => false, 'message' => 'Technician not found in your team.'], 404);
        }

        $query = $this->teamPayments($techIds)
            ->with(['directAppointment:id,book_id,sales_order_id,tech_id,status,customer_phone,created_at',
                    'directAppointment.technician:id,username,tech_id,phone']);

        // Exact reference lookup (what the technician / customer reads out).
        if ($request->filled('reference_id')) {
            $query->where('reference_id', trim($request->reference_id));
        }

        if ($request->filled('search')) {
            $term = trim($request->search);
            $query->where(fn($q) => $q->where('reference_id', 'like', "%{$term}%")
                ->orWhere('payment_id', 'like', "%{$term}%")
                ->orWhere('gateway_order_id', 'like', "%{$term}%")
                ->orWhere('book_id', 'like', "%{$term}%")
                ->orWhere('sales_order_id', 'like', "%{$term}%"));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('payment_type')) {
            $query->where('payment_type', $request->payment_type);
        }

        if ($request->filled('from_date')) {
            $query->where('created_at', '>=', Carbon::parse($request->from_date)->startOfDay());
        }

        if ($request->filled('to_date')) {
            $query->where('created_at', '<=', Carbon::parse($request->to_date)->endOfDay());
        }

        $paginator = $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($request->per_page ?: 20), ['*'], 'page', (int) ($request->page ?: 1));

        return response()->json([
            'status' => true,
            'data' => [
                'items' => collect($paginator->items())->map(fn($p) => $this->row($p))->values(),
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'total_pages'  => $paginator->lastPage(),
                    'per_page'     => $paginator->perPage(),
                    'total_items'  => $paginator->total(),
                ],
            ],
        ]);
    }

    public function show(Request $request, int $paymentId): JsonResponse
    {
        $payment = $this->findTeamPayment($request, $paymentId);

        if (! $payment) {
            return response()->json(['status' => false, 'message' => 'Payment not found in your team.'], 404);
        }

        $payment->load(['directAppointment.technician:id,username,tech_id,phone', 'directAppointment.payments']);

        return response()->json(['status' => true, 'data' => $this->row($payment, true)]);
    }

    public function sync(Request $request, int $paymentId, PaymentSyncController $syncer): JsonResponse
    {
        $payment = $this->findTeamPayment($request, $paymentId);

        if (! $payment) {
            return response()->json(['status' => false, 'message' => 'Payment not found in your team.'], 404);
        }

        if ($payment->status !== 'pending') {
            return response()->json([
                'status' => false,
                'message' => "Only pending payments can be synced; this payment is {$payment->status}.",
                'payment_status' => $payment->status,
            ], 422);
        }

        // One sync per payment at a time (double taps, two supervisors).
        $lock = Cache::lock("supervisor_payment_sync:{$payment->id}", 60);

        if (! $lock->get()) {
            return response()->json(['status' => false, 'message' => 'This payment is already being synced. Try again in a moment.'], 429);
        }

        try {
            $response = $syncer->syncPayment($payment);
        } finally {
            $lock->release();
        }

        $payment->refresh();

        $this->userLog->create(
            'supervisor_sync_payment',
            'Supervisor synced a pending payment',
            'قام المشرف بمزامنة دفعة معلقة',
            [
                'payment_row_id' => $payment->id,
                'book_id'        => $payment->book_id,
                'reference_id'   => $payment->reference_id,
                'payment_type'   => $payment->payment_type,
                'status_after'   => $payment->status,
                'http_status'    => $response->getStatusCode(),
            ],
            $request->user()->id,
        );

        return $response;
    }

    /** null = the requested technician_id is not in the team. */
    private function techIds(Request $request): ?Collection
    {
        $supervisor = $request->user();

        if ($request->filled('technician_id')) {
            $technician = SupervisorTeam::technician($supervisor, (int) $request->technician_id);

            return $technician ? collect([(string) $technician->tech_id]) : null;
        }

        return SupervisorTeam::techIds($supervisor);
    }

    private function teamPayments(Collection $techIds)
    {
        return DirectAppointmentPayment::query()
            ->whereHas('directAppointment', fn($q) => $q->whereIn('tech_id', $techIds->all()));
    }

    private function findTeamPayment(Request $request, int $paymentId): ?DirectAppointmentPayment
    {
        return $this->teamPayments(SupervisorTeam::techIds($request->user()))->whereKey($paymentId)->first();
    }

    private function row(DirectAppointmentPayment $payment, bool $withSiblings = false): array
    {
        $appointment = $payment->directAppointment;

        $row = [
            'id'               => $payment->id,
            'book_id'          => $payment->book_id,
            'sales_order_id'   => $payment->sales_order_id,
            'payment_type'     => $payment->payment_type,
            'reference_id'     => $payment->reference_id,
            'payment_id'       => $payment->payment_id,
            'gateway_order_id' => $payment->gateway_order_id,
            'price'            => (float) $payment->price,
            'status'           => $payment->status,
            'note'             => $payment->verification_note,
            'can_sync'         => $payment->status === 'pending',
            'created_at'       => $payment->created_at,
            'updated_at'       => $payment->updated_at,
            'appointment'      => $appointment ? [
                'id'             => $appointment->id,
                'book_id'        => $appointment->book_id,
                'sales_order_id' => $appointment->sales_order_id,
                'status'         => $appointment->status,
                'customer_phone' => $appointment->customer_phone,
                'technician'     => $appointment->technician?->only(['id', 'username', 'tech_id', 'phone']),
            ] : null,
        ];

        if ($withSiblings && $appointment) {
            $row['appointment']['payments'] = $appointment->payments
                ->map->only(['id', 'payment_type', 'reference_id', 'payment_id', 'price', 'status'])->values();
        }

        return $row;
    }
}
