<?php

namespace App\Actions\Schedules;

use App\Audit\AuditLogger;
use App\Models\Professional;
use App\Models\Unit;
use App\Models\UnitHour;
use App\Models\WorkSchedule;
use App\Support\Time\WeekIntervals;
use Illuminate\Support\Facades\DB;

/** Horário de funcionamento semanal da unidade (substitui a semana). Regras H1–H2. */
final class SaveUnitHours
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  list<array{weekday: int, intervals: list<array{start: string, end: string}>}>  $days
     * @return array{warnings: list<string>}
     */
    public function __invoke(Unit $unit, array $days): array
    {
        $week = array_fill(0, 7, []);
        foreach ($days as $d) {
            $week[$d['weekday']] = WeekIntervals::parseDay($d['weekday'], $d['intervals']);
        }

        return DB::transaction(function () use ($unit, $week) {
            Unit::query()->lockForUpdate()->findOrFail($unit->id);
            $before = HoursView::forUnit($unit);
            UnitHour::query()->where('unit_id', $unit->id)->delete();
            foreach ($week as $weekday => $intervals) {
                foreach ($intervals as [$start, $end]) {
                    UnitHour::create(['unit_id' => $unit->id, 'weekday' => $weekday, 'start_min' => $start, 'end_min' => $end]);
                }
            }
            $after = HoursView::forUnit($unit);
            if ($before !== $after) {
                $this->audit->record('unit.hours_updated', $unit, ['hours' => HoursView::summary($before)], ['hours' => HoursView::summary($after)], $unit->id);
            }

            return ['warnings' => $this->outsideHours($unit, $week)];
        });
    }

    /**
     * Expedientes que ficaram fora do novo horário (não são alterados automaticamente).
     *
     * @param  array<int, list<array{0: int, 1: int}>>  $week
     * @return list<string>
     */
    private function outsideHours(Unit $unit, array $week): array
    {
        $hasAny = array_filter($week) !== [];
        if (! $hasAny) {
            return [];
        }
        $warnings = [];
        $rows = WorkSchedule::query()->where('unit_id', $unit->id)->where('kind', WorkSchedule::WORK)->get();
        $names = Professional::query()->whereIn('id', $rows->pluck('professional_id'))->pluck('display_name', 'id');
        foreach ($rows as $row) {
            if (! WeekIntervals::insideAny([$row->start_min, $row->end_min], $week[$row->weekday])) {
                $warnings[] = "{$names[$row->professional_id]}: expediente de ".WeekIntervals::WEEKDAYS[$row->weekday]
                    .' ('.WeekIntervals::label([$row->start_min, $row->end_min]).') fica fora do novo horário.';
            }
        }

        return $warnings;
    }
}
