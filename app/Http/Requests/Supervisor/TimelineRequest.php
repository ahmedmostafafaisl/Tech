<?php

namespace App\Http\Requests\Supervisor;

use Illuminate\Foundation\Http\FormRequest;

/** Timeline window. */
class TimelineRequest extends FormRequest
{
    /** Role: route group middleware. Ownership: the service (SupervisorScope / ticket owner). */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'days'  => 'nullable|integer|min:1|max:90',
            'limit' => 'nullable|integer|min:1|max:500',
        ];
    }
}
