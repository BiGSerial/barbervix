<?php

namespace App\Actions\Stations;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Models\Station;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;

/** Cria/altera cadeira de uma unidade. Regra E1. */
final class SaveStation
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  array{name?: string, sector?: string|null, status?: string}  $data */
    public function __invoke(Unit $unit, ?Station $station, array $data): Station
    {
        return DB::transaction(function () use ($unit, $station, $data) {
            if (isset($data['name'])) {
                $exists = Station::query()->where('unit_id', $unit->id)
                    ->whereRaw('lower(name) = lower(?)', [trim($data['name'])])
                    ->when($station, fn ($q) => $q->where('id', '!=', $station->id))->exists();
                if ($exists) {
                    throw new BusinessRuleException('station_name_taken', 'Já existe uma cadeira com esse nome nesta unidade.', 409);
                }
            }

            if ($station === null) {
                $station = Station::create($data + ['unit_id' => $unit->id]);
                $this->audit->record('station.created', $station, null, $station->only(['name', 'sector']), $unit->id);

                return $station;
            }

            $before = $station->getAttributes();
            $station->fill($data)->save();
            [$old, $new] = AuditLogger::diff($before, $station);
            if ($new !== []) {
                $this->audit->record('station.updated', $station, $old, $new, $unit->id);
            }

            return $station;
        });
    }
}
