<?php

namespace App\Http\Requests\Supervisor;

use Illuminate\Foundation\Http\FormRequest;

/** Daily summary date (Riyadh). */
class DailySummaryRequest extends FormRequest
{
    /** Role: route group middleware. Ownership: the service (SupervisorScope / ticket owner). */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date' => 'nullable|date_format:Y-m-d|before_or_equal:today',
        ];
    }
}
