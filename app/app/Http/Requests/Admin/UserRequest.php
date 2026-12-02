<?php

namespace App\Http\Requests\Admin;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UserRequest extends FormRequest
{
    public function authorize(): bool
    {
        $target = $this->route('user');

        return $target ? $this->user()->can('update', $target) : $this->user()->can('users.manage');
    }

    public function rules(): array
    {
        $target = $this->route('user');
        $roles = array_keys(Permissions::ROLES);
        if (! $this->user()->hasRole(Permissions::SUPER_ADMIN)) {
            $roles = array_diff($roles, [Permissions::SUPER_ADMIN]);
        }

        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', Rule::unique('users')->ignore($target?->id)],
            'phone' => ['nullable', 'string', 'max:20'],
            'status' => ['required', Rule::in(['active', 'disabled'])],
            'roles' => ['array'],
            'roles.*' => [Rule::in($roles)],
            'password' => [$target ? 'nullable' : 'required', Password::min(10)],
            'scanner_pin' => ['nullable', 'digits_between:6,12'],
        ];
    }
}
