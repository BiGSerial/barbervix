<?php

namespace App\Http\Requests;

use App\Domain\Access\Permission;
use App\Domain\Branding\ThemePresets;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class BrandingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(TenantContext::class)->can(Permission::OrganizationManage);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'display_name' => ['sometimes', 'nullable', 'string', 'max:60'],
            'brand_color' => ['sometimes', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'theme' => ['sometimes', Rule::in(ThemePresets::keys())],
            'tv_theme' => ['sometimes', Rule::in(['dark', 'light'])],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['brand_color.regex' => 'Escolha uma cor válida (formato #RRGGBB).'];
    }
}
