<?php

namespace App\Actions\Queue;

use App\Audit\AuditLogger;
use App\Domain\Queue\DayStation;
use App\Exceptions\BusinessRuleException;
use App\Models\ProfessionalDayStation;
use App\Models\Station;
use App\Models\Unit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Define a cadeira do dia do profissional (1.13, D1–D2). A permissão é checada no controller. */
final class SetDayStation
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Unit $unit, string $professionalId, string $stationId, ?string $actorId): Station
    {
        $station = Station::query()->whereKey($stationId)->where('unit_id', $unit->id)->where('status', Station::STATUS_ACTIVE)->first()
            ?? throw new BusinessRuleException('station_not_found', 'Cadeira não encontrada ou fora de uso.');

        $save = function () use ($unit, $professionalId, $station, $actorId) {
            $row = ProfessionalDayStation::query()->where('unit_id', $unit->id)->where('professional_id', $professionalId)
                ->where('day', DayStation::today($unit))->lockForUpdate()->first();
            if ($row?->station_id === $station->id) {
                return;
            }
            $old = $row?->station_id === null ? null : Station::query()->whereKey($row->station_id)->value('name');
            $row ??= new ProfessionalDayStation(['unit_id' => $unit->id, 'professional_id' => $professionalId, 'day' => DayStation::today($unit)]);
            $row->fill(['station_id' => $station->id, 'set_by' => $actorId])->save();
            $this->audit->record('professional.day_station_set', $row, $old === null ? null : ['station_id' => $old], ['station_id' => $station->name], $unit->id);
        };

        try {
            DB::transaction($save);
        } catch (UniqueConstraintViolationException) {
            DB::transaction($save); // corrida: duas telas definindo ao mesmo tempo
        }

        return $station;
    }
}
