<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

final class ChangePasswordRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'max:200'],
            // Sem ->uncompromised(): exigiria consultar serviço externo (ver ADR-0004).
            'password' => ['required', 'string', 'confirmed', 'max:200', Password::min(10)->letters()->numbers()],
        ];
    }
}
