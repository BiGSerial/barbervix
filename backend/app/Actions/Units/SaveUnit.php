<?php

namespace App\Actions\Units;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;

/** Cria ou altera uma unidade da organização do contexto. */
final class SaveUnit
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  array<string, mixed>  $data  dados já validados (UnitRequest) */
    public function __invoke(?Unit $unit, array $data): Unit
    {
        $data = array_intersect_key($data, array_flip(Unit::EDITABLE));

        return DB::transaction(function () use ($unit, $data) {
            if ($unit === null) {
                $this->assertNameAvailable($data['name'], null);
                $unit = Unit::create($data + ['status' => Unit::STATUS_ACTIVE]);
                $this->audit->record('unit.created', $unit, null, $unit->only(Unit::EDITABLE), $unit->id);

                return $unit;
            }

            $unit = Unit::query()->lockForUpdate()->findOrFail($unit->id);

            if (isset($data['name'])) {
                $this->assertNameAvailable($data['name'], $unit->id);
            }

            $before = $unit->getAttributes();
            $unit->fill($data);
            $this->assertCoordinatesComplete($unit);
            $unit->save();

            [$old, $new] = AuditLogger::diff($before, $unit);
            if ($new !== []) {
                $this->audit->record('unit.updated', $unit, $old, $new, $unit->id);
            }

            return $unit;
        });
    }

    private function assertNameAvailable(string $name, ?string $exceptId): void
    {
        $exists = Unit::query()
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();

        if ($exists) {
            throw new BusinessRuleException('unit_name_taken', 'Já existe uma unidade com este nome.', 409);
        }
    }

    private function assertCoordinatesComplete(Unit $unit): void
    {
        if (($unit->latitude === null) !== ($unit->longitude === null)) {
            throw new BusinessRuleException('coordinates_incomplete', 'Informe latitude e longitude juntas.');
        }
    }
}
