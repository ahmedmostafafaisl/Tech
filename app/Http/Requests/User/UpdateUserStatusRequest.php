<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserStatusRequest extends FormRequest
{

    private ?string $denial = null;

    /** Previously always true; see UserManagementAuthorizer::statusDenial(). */
    public function authorize(): bool
    {
        $target = $this->route('user');
        $target = \App\Models\User::find($target instanceof \Illuminate\Database\Eloquent\Model ? $target->getKey() : $target);

        if (! $target) {
            return true;
        }

        $this->denial = \App\Services\Auth\UserManagementAuthorizer::statusDenial($this->user(), $target, $this->input('status'));

        return $this->denial === null;
    }

    protected function failedAuthorization(): void
    {
        throw new \Illuminate\Auth\Access\AuthorizationException($this->denial ?? 'This action is unauthorized.');
    }


    public function rules(): array
    {
        return [
            'status' => 'nullable|in:active,inactive',
        ];
    }
}
