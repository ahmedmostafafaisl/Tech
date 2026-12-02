<?php

namespace App\Http\Requests\Payment;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Admin update of a direct_appointment_payments row (see DirectAppointmentPaymentController). Every field is
 * `sometimes` — this is a partial update: only the keys actually present in the request body are validated
 * and written, everything else on the row is left untouched.
 */
class UpdateDirectAppointmentPaymentRequest extends FormRequest
{
    /** Access is enforced by the route middleware (auth:sanctum + can:update payments). */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'direct_appointment_id' => ['sometimes', 'integer', 'exists:direct_appointments,id'],
            'sales_order_id'        => ['sometimes', 'nullable', 'string', 'max:255'],
            'book_id'               => ['sometimes', 'nullable', 'string', 'max:255'],
            'price'                 => ['sometimes', 'numeric', 'min:0'],
            // Matches the live `status` enum on direct_appointment_payments (see migrations) — keep both in sync.
            'status'                => ['sometimes', 'string', 'in:pending,paid,failed,reversed,refunded'],
            'payment_type'          => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone'                 => ['sometimes', 'nullable', 'string', 'max:50'],
            'reference_id'          => ['sometimes', 'nullable', 'string', 'max:255'],
            'payment_id'            => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'status'  => false,
            'message' => 'The given data was invalid.',
            'errors'  => $validator->errors(),
        ], 422));
    }
}
