<?php

namespace App\Http\Requests\Support;

use Illuminate\Foundation\Http\FormRequest;

/** Needs-attention / alert thresholds. */
class SupervisorAlertSettingsRequest extends FormRequest
{
    /** Role: route group middleware. Ownership: the service (SupervisorScope / ticket owner). */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // see SupervisorAlertSettings::KEYS for ranges
            ...\App\Services\Supervisor\SupervisorAlertSettings::rules(),
        ];
    }
}
