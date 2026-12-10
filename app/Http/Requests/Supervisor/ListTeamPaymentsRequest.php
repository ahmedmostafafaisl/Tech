<?php

namespace App\Http\Requests\Supervisor;

use App\Services\Supervisor\SupervisorPaymentService;
use Illuminate\Foundation\Http\FormRequest;

class ListTeamPaymentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search'        => 'nullable|string|max:255',
            'reference_id'  => 'nullable|string|max:255',
            'status'        => 'nullable|in:' . implode(',', SupervisorPaymentService::STATUSES),
            'payment_type'  => 'nullable|string|max:50',
            'technician_id' => 'nullable|integer',
            'from_date'     => 'nullable|date_format:Y-m-d',
            'to_date'       => 'nullable|date_format:Y-m-d|after_or_equal:from_date',
            'page'          => 'nullable|integer|min:1',
            'per_page'      => 'nullable|integer|min:1|max:100',
        ];
    }
}
