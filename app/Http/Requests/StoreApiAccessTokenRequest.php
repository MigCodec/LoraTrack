<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\ApiAccessToken;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreApiAccessTokenRequest extends FormRequest
{
    public function rules(): array
    {
        $allowed = array_keys(array_filter(ApiAccessToken::PERMISSIONS, fn (string $permission): bool => $this->user()->hasPermission($permission), ARRAY_FILTER_USE_KEY));

        return [
            'name' => ['required', 'string', 'max:100'],
            'expires_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'permissions' => ['required', 'array', 'min:1', 'max:'.count(ApiAccessToken::PERMISSIONS)],
            'permissions.*' => ['required', 'string', 'distinct', Rule::in($allowed)],
        ];
    }

    public function messages(): array
    {
        return [
            'permissions.required' => 'Selecciona al menos un permiso.',
            'permissions.*.in' => 'Selecciona únicamente permisos de API que tengas en esta organización.',
            'expires_at.after_or_equal' => 'El vencimiento debe ser hoy o una fecha posterior.',
        ];
    }
}
