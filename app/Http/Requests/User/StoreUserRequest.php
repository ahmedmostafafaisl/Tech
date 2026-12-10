<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUserRequest extends FormRequest
{

    private ?string $denial = null;

    /** Creating users (and so giving them a role) is super_admin-only — see UserManagementAuthorizer. */
    public function authorize(): bool
    {
        $this->denial = \App\Services\Auth\UserManagementAuthorizer::createDenial($this->user());

        return $this->denial === null;
    }

    protected function failedAuthorization(): void
    {
        throw new \Illuminate\Auth\Access\AuthorizationException($this->denial ?? 'This action is unauthorized.');
    }


    public function rules(): array
    {
        return [
            'username' => 'required|string|unique:users,username',
            'email' => 'required|email|unique:users,email',
            'phone' => 'required|string|unique:users,phone',
            'pin_code' => 'nullable|string|min:4|max:6',
            'password' => 'nullable|string|min:6',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
            'role'     => 'sometimes|exists:roles,name',
            'type' => 'nullable|in:employee,tech',
            'department' => 'nullable|string',
        ];
    }
}
