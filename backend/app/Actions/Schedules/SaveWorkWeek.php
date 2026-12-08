<?php

namespace App\Actions\Schedules;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Models\Professional;
use App\Models\Unit;
use App\Models\UnitHour;
use App\Models\WorkSchedule;
use App\Support\Time\MinuteOfDay;
use App\Support\Time\WeekIntervals;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Expediente e pausas semanais de um profissional numa unidade (substitui a semana). Regras X1–X5. */
final class SaveWorkWeek
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  list<array{weekday: int, work: list<array{start: string, end: string}>, breaks: list<array{start: string, end: string}>}>  $days */
    public function __invoke(Professional $professional, Unit $unit, array $days): void
    {
        if (! $professional->units()->where('units.id', $unit->id)->exists()) {
            throw new BusinessRuleException('professional_not_in_unit', "{$professional->display_name} não atende em {$unit->name}. Inclua a unidade no cadastro do profissional.");
        }

        $hours = UnitHour::query()->where('unit_id', $unit->id)->get();
        $unitHasHours = $hours->isNotEmpty();

        $week = [];
        foreach ($days as $d) {
            $weekday = $d['weekday'];
            $dayName = WeekIntervals::WEEKDAYS[$weekday];
            $work = WeekIntervals::parseDay($weekday, $d['work'], 'expedientes');
            $breaks = WeekIntervals::parseDay($weekday, $d['breaks'], 'pausas');

            if ($unitHasHours) {
                $open = array_values($hours->where('weekday', $weekday)->map(fn (UnitHour $h) => [$h->start_min, $h->end_min])->all());
                foreach ($work as $w) {
                    if (! WeekIntervals::insideAny($w, $open)) {
                        throw new BusinessRuleException('outside_unit_hours', $open === []
                            ? "{$unit->name} fica fechada em {$dayName}."
                            : "O expediente de {$dayName} (".WeekIntervals::label($w).") fica fora do horário de funcionamento de {$unit->name}.");
                    }
                }
            }
            foreach ($breaks as $b) {
                if (! WeekIntervals::insideAny($b, $work)) {
                    throw new BusinessRuleException('break_outside_work', "A pausa de {$dayName} (".WeekIntervals::label($b).') precisa estar dentro do expediente.');
                }
            }
            $week[$weekday] = ['work' => $work, 'breaks' => $breaks];
        }

        DB::transaction(function () use ($professional, $unit, $week) {
            Professional::query()->lockForUpdate()->findOrFail($professional->id);
            $this->assertNoConflictElsewhere($professional, $unit, $week);

            $before = HoursView::forProfessional($professional, $unit);
            WorkSchedule::query()->where('professional_id', $professional->id)->where('unit_id', $unit->id)->delete();
            try {
                foreach ($week as $weekday => $day) {
                    foreach (['work' => WorkSchedule::WORK, 'breaks' => WorkSchedule::BREAK] as $key => $kind) {
                        foreach ($day[$key] as [$start, $end]) {
                            WorkSchedule::create([
                                'professional_id' => $professional->id, 'unit_id' => $unit->id,
                                'weekday' => $weekday, 'kind' => $kind, 'start_min' => $start, 'end_min' => $end,
                            ]);
                        }
                    }
                }
            } catch (QueryException $e) {
                if ($e->getCode() === '23P01') { // violação da restrição de exclusão (sobreposição)
                    throw new BusinessRuleException('schedule_overlap', 'O expediente se sobrepõe a outro do mesmo profissional.', 409);
                }
                throw $e;
            }
            $after = HoursView::forProfessional($professional, $unit);
            if ($before !== $after) {
                $this->audit->record('professional.schedule_updated', $professional,
                    ['unit' => $unit->name, 'schedule' => HoursView::summary($before)],
                    ['unit' => $unit->name, 'schedule' => HoursView::summary($after)], $unit->id);
            }
        });
    }

    /** @param  array<int, array{work: list<array{0: int, 1: int}>, breaks: list<array{0: int, 1: int}>}>  $week */
    private function assertNoConflictElsewhere(Professional $professional, Unit $unit, array $week): void
    {
        $others = WorkSchedule::query()->where('professional_id', $professional->id)
            ->where('unit_id', '!=', $unit->id)->where('kind', WorkSchedule::WORK)->get();
        foreach ($others as $o) {
            foreach ($week[$o->weekday]['work'] ?? [] as $w) {
                if (MinuteOfDay::overlaps($w, [$o->start_min, $o->end_min])) {
                    $otherUnit = Unit::query()->find($o->unit_id);
                    throw new BusinessRuleException('schedule_overlap',
                        "{$professional->display_name} já trabalha em {$otherUnit?->name} em ".WeekIntervals::WEEKDAYS[$o->weekday]
                        .' ('.WeekIntervals::label([$o->start_min, $o->end_min]).').', 409);
                }
            }
        }
    }
}
