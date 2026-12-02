<?php

namespace App\Http\Controllers\Api\Payment;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\UpdateDirectAppointmentPaymentRequest;
use App\Http\Resources\Dashboard\DirectPaymentResource;
use App\Models\DirectAppointmentPayment;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Admin-only editing of a single direct_appointment_payments row. Gated at the route (auth:sanctum +
 * can:update payments, routes/api.php) — this directly rewrites a payment's status/price/identifiers, so it
 * carries the same "update payments" permission as the other payment-mutating routes (e.g. clickpay/refund).
 *
 * There is deliberately no store()/destroy() here: creating/removing payment rows happens through the
 * actual payment flows (ClickPay, Tamara, Tabby, AlinmaPay, NearPay, ...), never by hand. This controller
 * only ever corrects an existing row — a case worked support ticket, a stuck/mismatched gateway reference,
 * etc.
 */
class DirectAppointmentPaymentController extends Controller
{
    /**
     * PUT /direct-appointment-payments/{direct_appointment_payment}
     *
     * Partial update: any of direct_appointment_id, sales_order_id, book_id, price, status, payment_type,
     * phone, reference_id, payment_id may be sent; only the keys present in the body are changed.
     */
    public function update(
        UpdateDirectAppointmentPaymentRequest $request,
        DirectAppointmentPayment $directAppointmentPayment
    ): JsonResponse {
        $validated = $request->validated();

        if ($validated === []) {
            return response()->json([
                'status'  => false,
                'message' => 'Nothing to update — send at least one of the editable fields.',
            ], 422);
        }

        $before = $directAppointmentPayment->only(array_keys($validated));

        $directAppointmentPayment->fill($validated);

        try {
            $directAppointmentPayment->save();
        } catch (QueryException $e) {
            // (book_id, payment_type, reference_id) has a unique index — see the migration that added
            // book_id. A change that collides with another row's combination fails here, not silently.
            if ((int) $e->getCode() === 23000) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Another payment already has this combination of book_id, payment_type and reference_id.',
                ], 409);
            }

            throw $e;
        }

        Log::warning('direct_appointment_payments row updated via admin API', [
            'id' => $directAppointmentPayment->id,
            'changed_fields' => array_keys($validated),
            'before' => $before,
            'after' => $directAppointmentPayment->only(array_keys($validated)),
            'by_user_id' => Auth::id(),
            'by_email' => Auth::user()?->email,
        ]);

        return response()->json([
            'status'  => true,
            'message' => 'Payment updated.',
            'data'    => new DirectPaymentResource($directAppointmentPayment->fresh()),
        ]);
    }
}
