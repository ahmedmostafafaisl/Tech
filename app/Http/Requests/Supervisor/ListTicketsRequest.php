<?php

namespace App\Http\Requests\Supervisor;

use Illuminate\Foundation\Http\FormRequest;

/** Ticket list filters. */
class ListTicketsRequest extends FormRequest
{
    /** Role: route group middleware. Ownership: the service (SupervisorScope / ticket owner). */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status'   => 'nullable|in:' . implode(',', \App\Models\SupportTicket::STATUSES),
            'assigned' => 'nullable|in:me,unassigned',
            'priority' => 'nullable|in:' . implode(',', \App\Models\SupportTicket::PRIORITIES),
            'page'     => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ];
    }
}
