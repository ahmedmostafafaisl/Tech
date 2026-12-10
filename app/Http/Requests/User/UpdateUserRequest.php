<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{

    private ?string $denial = null;

    /**
     * Previously always true: any signed-in user could change anyone's role (including to super_admin),
     * password, phone or status. Now checked against the target account — see UserManagementAuthorizer.
     * Serves both PUT /users/{user} and PUT /technician/users/{id}.
     */
    public function authorize(): bool
    {
        $target = $this->route('user') ?? $this->route('id');
        $target = \App\Models\User::find($target instanceof \Illuminate\Database\Eloquent\Model ? $target->getKey() : $target);

        if (! $target) {
            return true; // the controller answers 404
        }

        $this->denial = \App\Services\Auth\UserManagementAuthorizer::updateDenial($this->user(), $target, $this->all());

        return $this->denial === null;
    }

    protected function failedAuthorization(): void
    {
        throw new \Illuminate\Auth\Access\AuthorizationException($this->denial ?? 'This action is unauthorized.');
    }


    public function rules(): array
    {
        $userId = $this->route('user');
        $userId = is_object($userId) ? $userId->id : $userId;

        return [
            'username' => 'sometimes|string',
            'email'    => 'sometimes|email|unique:users,email,' . $userId,
            'phone'    => 'sometimes|string|unique:users,phone,' . $userId,
            'pin_code' => 'sometimes|string|min:4|max:6',
            'password' => 'sometimes|string|min:6',
            'image'    => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
            'role'     => 'sometimes|exists:roles,name',
            'status' => 'nullable|in:active,inactive',
            'tech_id' => 'sometimes',
            'technician_rec_id' => 'sometimes',
            'warehouse_id' => 'sometimes|string',
            'department' => 'nullable|string',

        ];
    }
}
