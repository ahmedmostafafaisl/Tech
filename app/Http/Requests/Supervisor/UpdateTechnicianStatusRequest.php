<?php

namespace App\Http\Requests\Supervisor;

use Illuminate\Foundation\Http\FormRequest;

/** Status change from the supervisor panel: reason is mandatory; "until" makes it a temporary suspension. */
class UpdateTechnicianStatusRequest extends FormRequest
{
    /** Role: route group middleware. Ownership: the service (SupervisorScope / ticket owner). */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => 'required|in:active,inactive',
            'reason' => 'required|string|min:3|max:500',
            'until'  => 'nullable|date|after:now',
        ];
    }
}
