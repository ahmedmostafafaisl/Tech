<?php

namespace App\Http\Requests\Payment;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class SyncPaymentRequest extends FormRequest
{
    /** Access is enforced by the route middleware (auth:sanctum). */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Optional: the payment's type is taken from direct_appointment_payments. When sent, the controller
            // checks it against the saved type of the matched payment (TABBY/TABI, TAMARA, E-COMMERCE/CLICKPAY,
            // ALINMAPAY, NEARPAY; any case).
            'payment_type' => ['nullable', 'string', 'max:50'],
            'reference_id' => ['required_without:payment_id', 'nullable', 'string', 'max:255'],
            // The gateway's own id (Tabby payment id, Tamara order id, ClickPay tran_ref, AlinmaPay
            // payment id, NearPay transaction id).
            'payment_id'   => ['required_without:reference_id', 'nullable', 'string', 'max:255'],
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
