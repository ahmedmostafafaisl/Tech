<?php

namespace App\Http\Requests\Supervisor;

use Illuminate\Foundation\Http\FormRequest;

/** A support ticket from a supervisor; technician / appointment must be in the team (checked by the service). */
class StoreTicketRequest extends FormRequest
{
    /** Role: route group middleware. Ownership: the service (SupervisorScope / ticket owner). */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'category'      => 'required|in:' . implode(',', \App\Models\SupportTicket::CATEGORIES),
            'priority'      => 'nullable|in:' . implode(',', \App\Models\SupportTicket::PRIORITIES),
            'subject'       => 'required|string|max:255',
            'description'   => 'required|string|max:5000',
            'technician_id' => 'nullable|integer',
            'appointment'   => 'nullable|string|max:50',
        ];
    }
}
