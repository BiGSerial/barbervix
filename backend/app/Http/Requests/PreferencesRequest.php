<?php

namespace App\Http\Requests;

use App\Domain\Preferences\UserPreferences;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class PreferencesRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'theme' => ['sometimes', Rule::in(UserPreferences::THEMES)],
            'text_size' => ['sometimes', Rule::in(UserPreferences::TEXT_SIZES)],
            'density' => ['sometimes', Rule::in(UserPreferences::DENSITIES)],
            'start_page' => ['sometimes', 'nullable', Rule::in(UserPreferences::startPageOptions())],
            'reduce_motion' => ['sometimes', 'boolean'],
        ];
    }
}
