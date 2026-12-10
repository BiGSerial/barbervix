<?php

namespace App\Domain\Closing;

use App\Models\FiscalEntity;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/** Escopo de um encerramento (1.29): empresa (CNPJ) ou "sem CNPJ", competência e as unidades dela. */
final class ClosingScope
{
    /** @param  Collection<int, Unit>  $units */
    public function __construct(
        public readonly ?FiscalEntity $entity,
        public readonly CarbonImmutable $month,
        public readonly Collection $units,
    ) {}

    public static function for(?FiscalEntity $entity, string $month): self
    {
        $units = Unit::query()->when($entity !== null, fn ($q) => $q->where('fiscal_entity_id', $entity?->id), fn ($q) => $q->whereNull('fiscal_entity_id'))
            ->orderBy('name')->get();

        return new self($entity, CarbonImmutable::parse($month.'-01'), $units);
    }

    /** @return list<string> */
    public function unitIds(): array
    {
        return array_values(array_map('strval', $this->units->modelKeys()));
    }

    /** O escopo cobre a empresa inteira: só quem acessa todas as unidades dela. */
    public function visibleTo(TenantContext $context): bool
    {
        $accessible = $context->accessibleUnitIds();

        return $this->units->isNotEmpty() && ($accessible === null || array_diff($this->unitIds(), $accessible) === []);
    }

    public function label(): string
    {
        return $this->entity !== null ? $this->entity->label() : 'Unidades sem CNPJ';
    }

    /** Chave da trava (advisory lock) do mês desta empresa. */
    public static function lockKey(string $organizationId, ?string $entityId, string $monthStart): string
    {
        return 'closing|'.$organizationId.'|'.($entityId ?? 'none').'|'.substr($monthStart, 0, 7);
    }
}
