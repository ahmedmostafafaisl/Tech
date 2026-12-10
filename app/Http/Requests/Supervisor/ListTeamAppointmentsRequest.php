<?php

namespace App\Http\Requests\Supervisor;

use Illuminate\Foundation\Http\FormRequest;

class ListTeamAppointmentsRequest extends FormRequest
{
    /** Role is enforced by the route group; team ownership by SupervisorScope. */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'technician_id' => 'nullable|integer',
            'search'        => 'nullable|string|max:100',
            'status'        => 'nullable|string|max:50',
            'from_date'     => 'nullable|date_format:Y-m-d',
            'to_date'       => 'nullable|date_format:Y-m-d|after_or_equal:from_date',
            'page'          => 'nullable|integer|min:1',
            'per_page'      => 'nullable|integer|min:1|max:100',
        ];
    }
}
