<?php

namespace App\Http\Requests;

use App\Domain\Access\Permission;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class DisplayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(TenantContext::class)->can(Permission::DisplaysManage);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            'unit_id' => [$creating ? 'required' : 'prohibited', 'uuid'],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:40'],
            'sectors' => ['sometimes', 'nullable', 'array', 'max:10'],
            'sectors.*' => ['string', 'max:40'],
            'show_professional' => ['sometimes', 'boolean'],
            'sound' => ['sometimes', 'boolean'],
            'highlight_sec' => ['sometimes', 'integer', 'between:5,120'],
            'history_count' => ['sometimes', 'integer', 'between:0,10'],
            'layout' => ['sometimes', Rule::in(['professionals', 'calls'])],
            'status' => [$creating ? 'prohibited' : 'sometimes', Rule::in(['active', 'inactive'])],
        ];
    }
}
