<?php

namespace App\Http\Requests\Settings;

use App\Services\Auth\DefaultOtp;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class UpdateDefaultOtpCodeRequest extends FormRequest
{
    /** Access is enforced by the route middleware (super_admin only). */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['code' => trim((string) $this->input('code'))]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'code' => [
                'required',
                'string',
                fn(string $attribute, mixed $value, \Closure $fail) => DefaultOtp::isValidCode((string) $value)
                    ?: $fail('The code must be exactly 4 digits.'),
            ],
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
