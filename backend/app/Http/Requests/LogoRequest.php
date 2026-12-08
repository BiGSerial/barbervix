<?php

namespace App\Http\Requests;

use App\Domain\Access\Permission;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\File;

final class LogoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(TenantContext::class)->can(Permission::OrganizationManage);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'logo' => [
                'required',
                // SVG fica de fora de propósito: pode carregar script.
                File::types(['png', 'jpg', 'jpeg', 'webp'])->max(2 * 1024),
                'dimensions:min_width=64,min_height=64,max_width=4096,max_height=4096',
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'logo.dimensions' => 'A imagem precisa ter entre 64 e 4096 pixels de lado.',
        ];
    }
}
