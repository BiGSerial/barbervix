<?php

namespace App\Actions\Fiscal;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Models\FiscalEntity;
use App\Models\Unit;
use App\Support\Fiscal\TaxId;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Empresa (CNPJ) do estabelecimento e unidades ligadas a ela (1.24a). */
final class SaveFiscalEntity
{
    private const FIELDS = ['legal_name', 'trade_name', 'tax_regime', 'municipal_registration', 'state_registration',
        'street', 'number', 'complement', 'district', 'city', 'state', 'postal_code', 'city_ibge', 'status'];

    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  array<string, mixed>  $data */
    public function save(?FiscalEntity $entity, array $data): FiscalEntity
    {
        $creating = $entity === null;
        $entity ??= new FiscalEntity;
        $fields = [];
        foreach (self::FIELDS as $key) {
            if (array_key_exists($key, $data)) {
                $v = $data[$key] === null ? null : trim((string) preg_replace('/\s+/u', ' ', (string) $data[$key]));
                $fields[$key] = $v === '' ? null : $v;
            }
        }
        if (isset($fields['postal_code'])) {
            $fields['postal_code'] = preg_replace('/\D/', '', $fields['postal_code']) ?: null;
        }
        if (isset($fields['state'])) {
            $fields['state'] = strtoupper($fields['state']);
        }
        if ($creating || array_key_exists('cnpj', $data)) {
            $cnpj = TaxId::normalize((string) ($data['cnpj'] ?? ''));
            if (! TaxId::isValidCnpj($cnpj)) {
                throw new BusinessRuleException('invalid_tax_identifier', 'CNPJ inválido. Confira os dígitos.', 422, ['cnpj' => ['CNPJ inválido.']]);
            }
            $fields['cnpj'] = $cnpj;
        }

        try {
            return DB::transaction(function () use ($entity, $fields, $creating, $data) {
                $before = $creating ? null : $entity->only(array_keys($fields));
                $entity->fill($fields)->save();
                if (array_key_exists('unit_ids', $data)) {
                    $ids = array_values(array_map('strval', (array) $data['unit_ids']));
                    $units = Unit::query()->whereKey($ids)->get();
                    if ($units->count() !== count(array_unique($ids))) {
                        throw new BusinessRuleException('invalid_unit', 'Alguma unidade não existe nesta barbearia.', 422);
                    }
                    Unit::query()->where('fiscal_entity_id', $entity->id)->whereKeyNot($ids)->update(['fiscal_entity_id' => null]);
                    Unit::query()->whereKey($ids)->update(['fiscal_entity_id' => $entity->id]);
                }
                $this->audit->record($creating ? 'fiscal_entity.created' : 'fiscal_entity.updated', $entity, $before, $entity->only(array_keys($fields)) + (
                    array_key_exists('unit_ids', $data) ? ['units' => Unit::query()->where('fiscal_entity_id', $entity->id)->orderBy('name')->pluck('name')->implode(', ') ?: '(nenhuma)'] : []
                ));

                return $entity;
            });
        } catch (UniqueConstraintViolationException) {
            throw new BusinessRuleException('duplicate_tax_identifier', 'Este CNPJ já está cadastrado nesta barbearia.', 409, ['cnpj' => ['CNPJ já cadastrado.']]);
        }
    }
}
