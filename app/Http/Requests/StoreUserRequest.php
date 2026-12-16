<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * name/email/password are the only required fields - everything else
     * a User row can hold (today: just 'role') is optional and defaults
     * sensibly (role defaults to "user" at the DB level) rather than
     * forcing the caller to repeat it on every creation.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', Password::defaults()],
            'role' => ['sometimes', 'nullable', Rule::enum(UserRole::class)],
        ];
    }
}
