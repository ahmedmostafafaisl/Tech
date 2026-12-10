<?php

namespace App\Services\Supervisor;

use App\Exceptions\ActionRefusedException;
use App\Http\Controllers\Api\Payment\PaymentSyncController;
use App\Models\DirectAppointmentPayment;
use App\Models\User;
use App\Repositories\Interfaces\SupervisorRepositoryInterface;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * Supervisor panel — direct appointment payments of the team. Read and sync only: supervisors can never change
 * amounts, statuses or references, delete a payment or mark one paid; a sync asks the gateway through the
 * existing trusted verification (PaymentSyncController::syncPayment, gateway chosen from the saved type).
 */
class SupervisorPaymentService
{
    public const STATUSES = ['pending', 'paid', 'failed', 'reversed', 'refunded'];

    public function __construct(
        private readonly SupervisorScope $scope,
        private readonly SupervisorRepositoryInterface $repository,
        private readonly SupervisorAudit $audit,
    ) {}

    public function paginate(User $supervisor, array $filters): LengthAwarePaginator
    {
        $techIds = $this->scope->techIdsFor($supervisor, isset($filters['technician_id']) ? (int) $filters['technician_id'] : null);

        $query = $this->repository->teamPayments($techIds)
            ->with(['directAppointment:id,book_id,sales_order_id,tech_id,status,customer_phone,created_at',
                    'directAppointment.technician:id,username,tech_id,phone']);

        if (! empty($filters['reference_id'])) {
            $query->where('reference_id', trim($filters['reference_id']));
        }

        if (! empty($filters['search'])) {
            $term = trim($filters['search']);
            $query->where(fn($q) => $q->where('reference_id', 'like', "%{$term}%")
                ->orWhere('payment_id', 'like', "%{$term}%")
                ->orWhere('gateway_order_id', 'like', "%{$term}%")
                ->orWhere('book_id', 'like', "%{$term}%")
                ->orWhere('sales_order_id', 'like', "%{$term}%"));
        }

        foreach (['status', 'payment_type'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }

        if (! empty($filters['from_date'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['from_date'])->startOfDay());
        }

        if (! empty($filters['to_date'])) {
            $query->where('created_at', '<=', Carbon::parse($filters['to_date'])->endOfDay());
        }

        $paginator = $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20), ['*'], 'page', (int) ($filters['page'] ?? 1));

        $paginator->setCollection($paginator->getCollection()->map(fn($p) => $this->row($p)));

        return $paginator;
    }

    public function show(User $supervisor, int $paymentId): array
    {
        $payment = $this->scope->paymentOrFail($supervisor, $paymentId);
        $payment->load(['directAppointment.technician:id,username,tech_id,phone', 'directAppointment.payments']);

        return $this->row($payment, true);
    }

    public function sync(User $supervisor, int $paymentId): JsonResponse
    {
        $payment = $this->scope->paymentOrFail($supervisor, $paymentId);

        if ($payment->status !== 'pending') {
            throw new ActionRefusedException(
                "Only pending payments can be synced; this payment is {$payment->status}.",
                422,
                ['payment_status' => $payment->status]
            );
        }

        $lock = Cache::lock("supervisor_payment_sync:{$payment->id}", 60);

        if (! $lock->get()) {
            throw new ActionRefusedException('This payment is already being synced. Try again in a moment.', 429);
        }

        try {
            $response = app(PaymentSyncController::class)->syncPayment($payment);
        } finally {
            $lock->release();
        }

        $payment->refresh();

        $this->audit->record($supervisor, 'sync_payment', 'Supervisor synced a pending payment', 'قام المشرف بمزامنة دفعة معلقة', [
            'payment_row_id' => $payment->id,
            'book_id'        => $payment->book_id,
            'reference_id'   => $payment->reference_id,
            'payment_type'   => $payment->payment_type,
            'status_after'   => $payment->status,
            'http_status'    => $response->getStatusCode(),
        ]);

        return $response;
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
