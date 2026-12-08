<?php

namespace App\Actions\Services;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Models\Service;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Cria/altera serviço do catálogo e onde (e por quanto) é oferecido. Regras S1–S3. */
final class SaveService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validado por ServiceRequest
     */
    public function __invoke(?Service $service, array $data): Service
    {
        /** @var list<array{unit_id: string, price_cents: int|null}>|null $units */
        $units = $data['units'] ?? null;
        $fields = array_intersect_key($data, array_flip(Service::EDITABLE));

        return DB::transaction(function () use ($service, $fields, $units) {
            if (isset($fields['name'])) {
                $this->assertNameAvailable($fields['name'], $service?->id);
            }

            $before = $service ? Service::query()->lockForUpdate()->findOrFail($service->id)->getAttributes() : null;
            $beforeUnits = $service ? $this->unitSnapshot($service) : null;

            $service = $service ?? new Service;
            $service->fill($fields);
            $service->save();

            if ($units !== null) {
                $this->syncUnits($service, $units);
            }

            $afterUnits = $this->unitSnapshot($service);
            if ($before === null) {
                $this->audit->record('service.created', $service, null, $service->only(Service::EDITABLE) + ['units' => $afterUnits]);
            } else {
                [$old, $new] = AuditLogger::diff($before, $service);
                if ($beforeUnits !== $afterUnits) {
                    $old['units'] = $beforeUnits;
                    $new['units'] = $afterUnits;
                }
                if ($new !== []) {
                    $this->audit->record('service.updated', $service, $old, $new);
                }
            }

            return $service->load('units');
        });
    }

    /**
     * Só altera as unidades que a pessoa acessa; as demais ficam como estavam (S2).
     *
     * @param  list<array{unit_id: string, price_cents: int|null}>  $units
     */
    private function syncUnits(Service $service, array $units): void
    {
        $accessible = $this->context->accessibleUnitIds();
        $wanted = [];
        foreach ($units as $row) {
            $unit = $this->context->accessibleUnit($row['unit_id'])
                ?? throw new BusinessRuleException('unit_not_found', 'Unidade não encontrada ou fora do seu acesso.');
            if ($unit->status !== Unit::STATUS_ACTIVE) {
                throw new BusinessRuleException('unit_inactive', "A unidade {$unit->name} está desativada.");
            }
            $wanted[$unit->id] = ['price_cents' => $row['price_cents']];
        }

        $current = $service->units()->get();
        $keep = [];
        foreach ($current as $unit) {
            if ($accessible !== null && ! in_array($unit->id, $accessible, true)) {
                /** @var object{price_cents: int|null} $pivot */
                $pivot = $unit->getRelation('pivot');
                $keep[$unit->id] = ['price_cents' => $pivot->price_cents];
            }
        }

        $service->units()->sync($keep + $wanted);
    }

    /** @return array<string, int|null> */
    private function unitSnapshot(Service $service): array
    {
        $out = [];
        foreach ($service->units()->orderBy('name')->get() as $unit) {
            /** @var object{price_cents: int|null} $pivot */
            $pivot = $unit->getRelation('pivot');
            $out[$unit->name] = $pivot->price_cents;
        }

        return $out;
    }

    private function assertNameAvailable(string $name, ?string $ignoreId): void
    {
        $exists = Service::query()
            ->whereRaw('lower(name) = lower(?)', [trim($name)])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();

        if ($exists) {
            throw new BusinessRuleException('service_name_taken', 'Já existe um serviço com esse nome.', 409);
        }
    }
}
