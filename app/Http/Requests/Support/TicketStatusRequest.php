<?php

namespace App\Http\Requests\Support;

use Illuminate\Foundation\Http\FormRequest;

/** Support-side ticket status change (allowed transitions in SupportTicketService). */
class TicketStatusRequest extends FormRequest
{
    /** Role: route group middleware. Ownership: the service (SupervisorScope / ticket owner). */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => 'required|in:in_progress,resolved,closed',
        ];
    }
}
