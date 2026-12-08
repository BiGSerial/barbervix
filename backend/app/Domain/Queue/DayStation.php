<?php

namespace App\Domain\Queue;

use App\Models\ProfessionalDayStation;
use App\Models\Station;
use App\Models\Unit;
use App\Models\Visit;
use Carbon\CarbonImmutable;

/** Consulta da cadeira do dia e da sugestão (1.13, D1 e D3). */
final class DayStation
{
    public static function today(Unit $unit): string
    {
        return CarbonImmutable::now()->setTimezone($unit->timezone)->toDateString();
    }

    /** Cadeira do dia, se ainda estiver em uso. */
    public static function current(Unit $unit, string $professionalId): ?Station
    {
        $row = ProfessionalDayStation::query()->with('station')->where('unit_id', $unit->id)
            ->where('professional_id', $professionalId)->where('day', self::today($unit))->first();

        return $row !== null && $row->station->status === Station::STATUS_ACTIVE ? $row->station : null;
    }

    /** Último dia com cadeira definida; sem histórico, a última usada numa chamada (D3). */
    public static function suggested(Unit $unit, string $professionalId): ?Station
    {
        $id = ProfessionalDayStation::query()->where('unit_id', $unit->id)->where('professional_id', $professionalId)
            ->orderByDesc('day')->value('station_id')
            ?? Visit::query()->where('unit_id', $unit->id)->where('professional_id', $professionalId)
                ->whereNotNull('station_id')->orderByDesc('called_at')->value('station_id');

        return $id === null ? null : Station::query()->whereKey($id)->where('unit_id', $unit->id)->where('status', Station::STATUS_ACTIVE)->first();
    }

    /**
     * Outros profissionais na mesma cadeira hoje (D6).
     *
     * @return list<string> nomes de exibição
     */
    public static function sharedWith(Unit $unit, string $stationId, string $professionalId): array
    {
        return array_values(ProfessionalDayStation::query()->join('professionals', 'professionals.id', '=', 'professional_day_stations.professional_id')
            ->where('professional_day_stations.unit_id', $unit->id)->where('day', self::today($unit))
            ->where('station_id', $stationId)->where('professional_id', '!=', $professionalId)
            ->orderBy('professionals.display_name')->pluck('professionals.display_name')->map(fn ($n) => (string) $n)->all());
    }
}
