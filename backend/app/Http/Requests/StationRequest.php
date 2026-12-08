<?php

namespace App\Http\Requests;

use App\Domain\Access\Permission;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(TenantContext::class)->can(Permission::UnitsManage);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:40'],
            'sector' => ['sometimes', 'nullable', 'string', 'max:40'],
            'status' => [$creating ? 'prohibited' : 'sometimes', Rule::in(['active', 'inactive'])],
        ];
    }
}
