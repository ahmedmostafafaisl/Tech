<?php

namespace App\Http\Requests\Supervisor;

use Illuminate\Foundation\Http\FormRequest;

/** The supervisor app's FCM token (null to stop pushes). */
class RegisterDeviceRequest extends FormRequest
{
    /** Role: route group middleware. Ownership: the service (SupervisorScope / ticket owner). */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'fcm_token' => 'present|nullable|string|max:500',
        ];
    }
}
