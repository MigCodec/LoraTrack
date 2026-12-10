<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\UserRole;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreOrganizationUserRequest extends FormRequest
{
    protected $errorBag = 'createUser';

    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'role' => ['required', Rule::enum(UserRole::class)],
            'access_type' => ['required', Rule::in(['permanent', 'until'])],
            'expires_at' => ['nullable', 'exclude_unless:access_type,until', 'required_if:access_type,until', 'date', 'after_or_equal:today'],
            'password' => ['bail', 'required', 'string', 'confirmed', Password::min(12), function (string $attribute, string $value, Closure $fail): void {
                if (config('hashing.driver') === 'bcrypt' && strlen($value) > 72) {
                    $fail('La contraseña puede ocupar hasta 72 bytes.');
                }
            }],
        ];
    }

    public function messages(): array
    {
        return [
            'password.confirmed' => 'La confirmación de contraseña no coincide.',
            'password.min' => 'La contraseña debe tener al menos 12 caracteres.',
            'expires_at.required_if' => 'Indica la fecha de vencimiento del acceso.',
            'expires_at.after_or_equal' => 'El acceso debe vencer hoy o en una fecha posterior.',
        ];
    }
}
