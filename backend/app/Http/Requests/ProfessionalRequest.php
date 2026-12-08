<?php

namespace App\Http\Requests;

use App\Domain\Access\Permission;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ProfessionalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(TenantContext::class)->can(Permission::ProfessionalsManage);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            'display_name' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:60'],
            'membership_id' => ['sometimes', 'nullable', 'uuid'],
            'status' => [$creating ? 'prohibited' : 'sometimes', Rule::in(['active', 'inactive'])],
            'unit_ids' => [$creating ? 'required' : 'sometimes', 'array', 'min:1', 'max:200'],
            'unit_ids.*' => ['uuid', 'distinct'],
            'services' => ['sometimes', 'array', 'max:500'],
            'services.*.service_id' => ['required', 'uuid', 'distinct'],
            'services.*.duration_min' => ['present', 'nullable', 'integer', 'between:5,480', 'multiple_of:5'],
        ];
    }
}
