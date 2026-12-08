<?php

namespace App\Http\Requests;

use App\Domain\Access\Permission;
use App\Domain\Units\UnitOptions;
use App\Support\Tenancy\TenantContext;
use DateTimeZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UnitRequest extends FormRequest
{
    /** Permissão checada antes da validação: quem não pode agir não recebe detalhes de validação. */
    public function authorize(): bool
    {
        return app(TenantContext::class)->can(Permission::UnitsManage);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'min:2', 'max:120'],
            'timezone' => [$required, 'string', Rule::in(DateTimeZone::listIdentifiers(DateTimeZone::AMERICA))],
            'phone' => ['nullable', 'string', 'regex:/^\+?[0-9 ()\-]{8,20}$/'],
            'address_line' => ['nullable', 'string', 'max:200'],
            'city' => ['nullable', 'string', 'max:80'],
            'state' => ['nullable', Rule::in(UnitOptions::STATES)],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'panel_name_format' => ['sometimes', Rule::in(array_keys(UnitOptions::PANEL_NAME_FORMATS))],
            'late_tolerance_min' => ['sometimes', 'integer', 'between:0,60'],
            'checkin_deadline_min' => ['sometimes', 'integer', 'between:-60,30'],
            'appointment_priority' => ['sometimes', Rule::in(array_keys(UnitOptions::APPOINTMENT_PRIORITIES))],
            'slot_interval_min' => ['sometimes', 'integer', Rule::in(UnitOptions::SLOT_INTERVALS)],
            'checkin_radius_m' => ['sometimes', 'integer', 'between:'.UnitOptions::RADIUS_MIN.','.UnitOptions::RADIUS_MAX],
            'status' => [$creating ? 'prohibited' : 'sometimes', Rule::in(['active', 'inactive'])],
        ];
    }
}
