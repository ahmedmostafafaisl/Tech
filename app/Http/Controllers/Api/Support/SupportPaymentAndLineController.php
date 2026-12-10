<?php

namespace App\Http\Controllers\Api\Support;

use App\Http\Controllers\Controller;
use App\Models\DirectAppointment;
use App\Models\DirectAppointmentLine;
use App\Models\DirectAppointmentPayment;
use App\Services\Logs\UserLogService;
use App\Services\Payment\DuplicatePaymentReference;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Support panel — a direct appointment's payments and lines. Editing an existing payment uses the existing
 * DirectAppointmentPaymentController::update (routes/support.php points at it).
 */
class SupportPaymentAndLineController extends Controller
{
    public function __construct(private readonly UserLogService $userLog) {}

    /**
     * POST /support/direct-appointments/{id}/payments — create one payment on the appointment.
     * sales_order_id / book_id / phone default to the appointment's own; payment_type is normalised the same
     * way send-payment-links stores it (TABBY -> TABI, ...).
     */
    public function storePayment(Request $request, int $id): JsonResponse
    {
        $appointment = DirectAppointment::find($id);

        if (! $appointment) {
            return response()->json(['status' => false, 'message' => 'Direct appointment not found.'], 404);
        }

        $validated = $request->validate([
            'payment_type'      => 'required|string|max:50',
            'price'             => 'required|numeric|min:0',
            'status'            => 'required|string|in:pending,paid,failed,reversed,refunded',
            'reference_id'      => 'nullable|string|max:255',
            'payment_id'        => 'nullable|string|max:255',
            'phone'             => 'nullable|string|max:50',
            'verification_note' => 'nullable|string|max:1000',
        ]);

        $paymentType = DuplicatePaymentReference::normalizeType($validated['payment_type']);

        try {
            $payment = DirectAppointmentPayment::create([
                'direct_appointment_id' => $appointment->id,
                'sales_order_id'        => $appointment->sales_order_id,
                'book_id'               => $appointment->book_id,
                'price'                 => $validated['price'],
                'status'                => $validated['status'],
                'payment_type'          => $paymentType,
                'reference_id'          => $validated['reference_id'] ?? null,
                'payment_id'            => $validated['payment_id'] ?? null,
                'phone'                 => $validated['phone'] ?? $appointment->customer_phone,
                'verification_note'     => $validated['verification_note'] ?? 'created by support',
            ]);
        } catch (QueryException $e) {
            if ((int) $e->getCode() === 23000) {
                return response()->json([
                    'status' => false,
                    'message' => 'A payment with this booking, payment type and reference_id already exists.',
                ], 409);
            }

            throw $e;
        }

        $this->log('support_create_payment', 'Support created a payment', 'إنشاء دفعة من الدعم', [
            'appointment_id' => $appointment->id,
            'payment' => $payment->toArray(),
        ]);

        return response()->json(['status' => true, 'message' => 'Payment created.', 'data' => $payment], 201);
    }

    /** PUT /support/direct-appointments/{id}/lines/{lineId} — partial update of one line. */
    public function updateLine(Request $request, int $id, int $lineId): JsonResponse
    {
        $line = DirectAppointmentLine::where('direct_appointment_id', $id)->find($lineId);

        if (! $line) {
            return response()->json(['status' => false, 'message' => 'Line not found on this appointment.'], 404);
        }

        $validated = $request->validate([
            'ItemNumber'             => 'sometimes|nullable|string|max:255',
            'ProductName'            => 'sometimes|nullable|string|max:255',
            'ProductRecId'           => 'sometimes|nullable|integer',
            'SaleslineId'            => 'sometimes|nullable|integer',
            'OrderTypeRecId'         => 'sometimes|nullable|integer',
            'OrderTypeId'            => 'sometimes|nullable|string|max:255',
            'IsPaid'                 => 'sometimes|boolean',
            'Quantity'               => 'sometimes|numeric|min:0',
            'max_quantity'           => 'sometimes|nullable|integer|min:0',
            'UnitPrice'              => 'sometimes|numeric|min:0',
            'TotalAmount'            => 'sometimes|numeric|min:0',
            'Discount'               => 'sometimes|numeric|min:0',
            'WarrantyStatus'         => 'sometimes|nullable|string|max:255',
            'PaymentMethodRecId'     => 'sometimes|nullable|integer',
            'PaymentMethod'          => 'sometimes|nullable|string|max:255',
            'PaymentReference'       => 'sometimes|nullable|string|max:255',
            'ItemIdCommonIssue'      => 'sometimes|nullable|string|max:255',
            'DescriptionCommonIssue' => 'sometimes|nullable|string|max:1000',
        ]);

        if ($validated === []) {
            return response()->json(['status' => false, 'message' => 'Nothing to update.'], 422);
        }

        $before = $line->only(array_keys($validated));
        $line->update($validated);

        $this->log('support_update_line', 'Support edited an appointment line', 'تعديل بند موعد من الدعم', [
            'appointment_id' => $id,
            'line_id' => $line->id,
            'before' => $before,
            'after' => $line->only(array_keys($validated)),
        ]);

        return response()->json(['status' => true, 'message' => 'Line updated.', 'data' => $line->fresh()]);
    }

    private function log(string $action, string $en, string $ar, array $body): void
    {
        try {
            $this->userLog->create(action: $action, descriptionEn: $en, descriptionAr: $ar, body: $body, userId: Auth::id());
        } catch (\Throwable $e) {
            Log::warning('Support action could not be written to user_logs', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }
}
