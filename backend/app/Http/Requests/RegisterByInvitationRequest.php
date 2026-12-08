<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

final class RegisterByInvitationRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            // Mesma política da troca de senha (ADR-0004).
            'password' => ['required', 'string', 'confirmed', 'max:200', Password::min(10)->letters()->numbers()],
        ];
    }
}
