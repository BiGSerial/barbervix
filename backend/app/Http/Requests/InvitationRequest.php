<?php

namespace App\Http\Requests;

use App\Domain\Access\Permission;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;

final class InvitationRequest extends FormRequest
{
    /** Permissão checada antes da validação: quem não pode agir não recebe detalhes de validação. */
    public function authorize(): bool
    {
        return app(TenantContext::class)->can(Permission::MembersManage);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'role_id' => ['required', 'uuid'],
            'all_units' => ['required', 'boolean'],
            'unit_ids' => ['array', 'max:200'],
            'unit_ids.*' => ['uuid'],
        ];
    }

    /**
     * Dados validados no formato esperado por InviteMember::create().
     *
     * @return array{name: string, email: string, role_id: string, all_units: bool, unit_ids: list<string>}
     */
    public function forCreate(): array
    {
        return [
            'name' => $this->string('name')->trim()->toString(),
            'email' => $this->string('email')->trim()->toString(),
            'role_id' => $this->string('role_id')->toString(),
            'all_units' => $this->boolean('all_units'),
            'unit_ids' => array_values(array_map(strval(...), $this->array('unit_ids'))),
        ];
    }
}
