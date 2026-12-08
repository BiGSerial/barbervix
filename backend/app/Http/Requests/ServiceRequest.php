<?php

namespace App\Http\Requests;

use App\Domain\Access\Permission;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ServiceRequest extends FormRequest
{
    public const MAX_PRICE_CENTS = 10_000_000; // R$ 100.000,00: barreira contra erro de digitação

    public function authorize(): bool
    {
        return app(TenantContext::class)->can(Permission::ServicesManage);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'max:80'],
            'description' => ['sometimes', 'nullable', 'string', 'max:300'],
            'duration_min' => [$req, 'integer', 'between:5,480', 'multiple_of:5'],
            'buffer_min' => ['sometimes', 'integer', 'between:0,60'],
            'price_cents' => [$req, 'integer', 'between:0,'.self::MAX_PRICE_CENTS],
            'status' => [$creating ? 'prohibited' : 'sometimes', Rule::in(['active', 'inactive'])],
            'units' => ['sometimes', 'array', 'max:200'],
            'units.*.unit_id' => ['required', 'uuid', 'distinct'],
            'units.*.price_cents' => ['present', 'nullable', 'integer', 'between:0,'.self::MAX_PRICE_CENTS],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['duration_min.multiple_of' => 'A duração precisa ser múltipla de 5 minutos.'];
    }
}
