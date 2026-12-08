<?php

namespace App\Http\Requests;

use App\Domain\Access\Permission;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class MemberRequest extends FormRequest
{
    /** Permissão checada antes da validação: quem não pode agir não recebe detalhes de validação. */
    public function authorize(): bool
    {
        return app(TenantContext::class)->can(Permission::MembersManage);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        if ($this->isMethod('post')) {
            return [
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'email' => ['required', 'string', 'email:rfc', 'max:254'],
                'role_id' => ['required', 'uuid'],
                'all_units' => ['required', 'boolean'],
                'unit_ids' => ['array', 'max:200'],
                'unit_ids.*' => ['uuid'],
            ];
        }

        return [
            'role_id' => ['sometimes', 'uuid'],
            'all_units' => ['sometimes', 'boolean'],
            'unit_ids' => ['sometimes', 'array', 'max:200'],
            'unit_ids.*' => ['uuid'],
            'status' => ['sometimes', Rule::in(['active', 'disabled'])],
        ];
    }

    /**
     * Dados validados no formato esperado por SaveMember::create().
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
            'unit_ids' => $this->unitIds(),
        ];
    }

    /**
     * Somente os campos enviados, no formato esperado por SaveMember::update().
     *
     * @return array{role_id?: string, all_units?: bool, unit_ids?: list<string>, status?: string}
     */
    public function forUpdate(): array
    {
        $data = [];
        if ($this->has('role_id')) {
            $data['role_id'] = $this->string('role_id')->toString();
        }
        if ($this->has('all_units')) {
            $data['all_units'] = $this->boolean('all_units');
        }
        if ($this->has('unit_ids')) {
            $data['unit_ids'] = $this->unitIds();
        }
        if ($this->has('status')) {
            $data['status'] = $this->string('status')->toString();
        }

        return $data;
    }

    /** @return list<string> */
    private function unitIds(): array
    {
        return array_values(array_map(strval(...), $this->array('unit_ids')));
    }
}
