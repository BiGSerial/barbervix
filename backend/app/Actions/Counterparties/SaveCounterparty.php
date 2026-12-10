<?php

namespace App\Actions\Counterparties;

use App\Audit\AuditLogger;
use App\Domain\Counterparties\CounterpartyRole;
use App\Exceptions\BusinessRuleException;
use App\Models\Client;
use App\Models\Counterparty;
use App\Models\Professional;
use App\Support\Contact\Phone;
use App\Support\Fiscal\TaxId;
use App\Support\Security\BlindIndex;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Cadastro de contrapartes (1.24a, contabil.md §1).
 *
 * - CPF para pessoa física, CNPJ (numérico ou alfanumérico) para jurídica, nunca obrigatório por
 *   padrão: só quando a operação exigir (documento fiscal, venda a prazo com política de crédito).
 * - Documento duplicado na organização: 409 duplicate_tax_identifier. O id do cadastro existente só
 *   volta para quem pode ver contrapartes, sem o documento.
 * - Auditoria registra que o documento mudou, nunca o valor.
 */
final class SaveCounterparty
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
        private readonly BlindIndex $index,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function create(array $data, ?string $actorId): Counterparty
    {
        return $this->save(new Counterparty, $data, $actorId);
    }

    /** @param  array<string, mixed>  $data */
    public function update(Counterparty $counterparty, array $data): Counterparty
    {
        return $this->save($counterparty, $data, null);
    }

    /** @param  array<string, mixed>  $data */
    private function save(Counterparty $model, array $data, ?string $actorId): Counterparty
    {
        $creating = ! $model->exists;
        $kind = (string) ($data['kind'] ?? $model->kind ?? 'person');
        $fields = [];
        foreach (['name', 'trade_name', 'municipal_registration', 'state_registration', 'notes', 'status', ...Counterparty::ADDRESS] as $key) {
            if (array_key_exists($key, $data)) {
                $value = $data[$key] === null ? null : self::clean((string) $data[$key]);
                $fields[$key] = $value === '' ? null : $value;
            }
        }
        if (isset($fields['postal_code'])) {
            $fields['postal_code'] = preg_replace('/\D/', '', $fields['postal_code']) ?: null;
        }
        if (isset($fields['state'])) {
            $fields['state'] = strtoupper($fields['state']);
        }
        if ($creating || array_key_exists('kind', $data)) {
            $fields['kind'] = $kind;
        }
        if (array_key_exists('roles', $data)) {
            $roles = array_values(array_unique(array_map('strval', (array) $data['roles'])));
            $fields['roles'] = array_values(array_intersect(CounterpartyRole::values(), $roles));
        }
        $taxId = null;
        $taxIdChanged = false;
        if (array_key_exists('tax_id', $data)) {
            $raw = trim((string) ($data['tax_id'] ?? ''));
            $taxIdChanged = true;
            if ($raw !== '') {
                $taxId = TaxId::normalize($raw);
                $type = TaxId::detect($taxId);
                $expected = $kind === 'company' ? TaxId::CNPJ : TaxId::CPF;
                if ($type !== $expected || ! TaxId::isValid($type, $taxId)) {
                    throw new BusinessRuleException('invalid_tax_identifier', TaxId::label($expected).' inválido. Confira os dígitos.', 422,
                        ['tax_id' => [TaxId::label($expected).' inválido.']]);
                }
            }
        } elseif (! $creating && $kind !== $model->kind && $model->tax_id_type !== null) {
            throw new BusinessRuleException('invalid_tax_identifier', 'Para mudar entre pessoa física e jurídica, informe o documento correspondente.', 422, ['tax_id' => ['Informe o documento.']]);
        }
        foreach (['email', 'phone'] as $contact) {
            if (array_key_exists($contact, $data)) {
                $raw = trim((string) ($data[$contact] ?? ''));
                if ($contact === 'phone' && $raw !== '') {
                    $raw = Phone::normalize($raw) ?? throw new BusinessRuleException('invalid_phone', 'Telefone inválido. Use DDD + número.', 422, ['phone' => ['Telefone inválido.']]);
                }
                $fields[$contact] = $raw === '' ? null : $raw;
            }
        }

        if ($taxIdChanged && $taxId !== null) {
            $this->assertUnique($kind === 'company' ? TaxId::CNPJ : TaxId::CPF, $taxId, $model->exists ? $model->id : null);
        }

        try {
            return DB::transaction(function () use ($model, $fields, $taxId, $taxIdChanged, $kind, $creating, $actorId, $data) {
                $before = $creating ? null : $this->describe($model);
                $model->fill($fields);
                if ($taxIdChanged) {
                    $model->tax_id_type = $taxId === null ? null : ($kind === 'company' ? TaxId::CNPJ : TaxId::CPF);
                    $model->tax_id = $taxId;
                }
                if ($creating) {
                    $model->created_by = $actorId;
                    foreach (['client_id' => Client::class, 'professional_id' => Professional::class] as $link => $class) {
                        if (! empty($data[$link])) {
                            // vínculo com cadastro existente: precisa ser desta organização (escopo global)
                            $class::query()->findOrFail((string) $data[$link]);
                            $model->{$link} = (string) $data[$link];
                        }
                    }
                }
                $model->save();
                $after = $this->describe($model);
                if ($creating) {
                    $this->audit->record('counterparty.created', $model, null, $after);
                } else {
                    $old = array_diff_assoc($before, $after);
                    $new = array_intersect_key($after, $old);
                    if ($taxIdChanged && $model->wasChanged('tax_id_hash')) {
                        $old['tax_id'] = '(alterado)';
                        $new['tax_id'] = '(alterado)';
                    }
                    if ($old !== []) {
                        $this->audit->record('counterparty.updated', $model, $old, $new);
                    }
                }

                return $model;
            });
        } catch (UniqueConstraintViolationException) {
            // duas recepções cadastrando o mesmo documento ao mesmo tempo
            $this->assertUnique($kind === 'company' ? TaxId::CNPJ : TaxId::CPF, (string) $taxId, $model->exists ? $model->id : null);
            throw new BusinessRuleException('duplicate_tax_identifier', 'Este documento já está cadastrado.', 409);
        }
    }

    /** Achar pelo documento exato (índice cego), sem decifrar ninguém. */
    public function findByTaxId(string $raw): ?Counterparty
    {
        $normalized = TaxId::normalize($raw);
        $type = TaxId::detect($normalized);
        if ($type === null) {
            return null;
        }

        return Counterparty::query()->where('tax_id_hash', $this->index->taxId($this->context->organizationId(), $type, $normalized))->first();
    }

    private function assertUnique(string $type, string $normalized, ?string $ignoreId): void
    {
        $existing = Counterparty::query()->where('tax_id_hash', $this->index->taxId($this->context->organizationId(), $type, $normalized))
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))->first(['id', 'name']);
        if ($existing !== null) {
            throw new BusinessRuleException('duplicate_tax_identifier', 'Este '.TaxId::label($type).' já está cadastrado para '.$existing->name.'.', 409,
                ['tax_id' => ['Documento já cadastrado.']], ['counterparty_id' => $existing->id]);
        }
    }

    /** @return array<string, string> sem documento nem contato (LGPD) */
    private function describe(Counterparty $c): array
    {
        return array_filter([
            'name' => $c->name, 'kind' => $c->kind === 'company' ? 'Pessoa jurídica' : 'Pessoa física', 'trade_name' => $c->trade_name,
            'roles' => implode(', ', array_map(fn ($r) => CounterpartyRole::from($r)->label(), $c->roles)),
            'city' => $c->city, 'state' => $c->state, 'status' => $c->status === 'active' ? 'Ativa' : 'Inativa',
            'has_tax_id' => $c->tax_id_type === null ? 'não' : 'sim',
        ], fn ($v) => $v !== null && $v !== '');
    }

    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
