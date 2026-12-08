<?php

namespace App\Http\Requests;

use App\Domain\Access\Permission;
use App\Support\Tenancy\TenantContext;
use DateTimeZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UnitRequest extends FormRequest
{
    private const UFS = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA',
        'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'];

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
            'state' => ['nullable', Rule::in(self::UFS)],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'checkin_radius_m' => ['sometimes', 'integer', 'between:30,2000'],
            'status' => [$creating ? 'prohibited' : 'sometimes', Rule::in(['active', 'inactive'])],
        ];
    }
}
