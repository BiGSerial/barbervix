<?php

namespace App\Actions\Schedules;

use App\Models\Professional;
use App\Models\Unit;
use App\Models\UnitHour;
use App\Models\WorkSchedule;
use App\Support\Time\MinuteOfDay;
use App\Support\Time\WeekIntervals;

/** Formatos de leitura de semanas (API e auditoria). */
final class HoursView
{
    /** @return list<array{weekday: int, label: string, intervals: list<array{start: string, end: string}>}> */
    public static function forUnit(Unit $unit): array
    {
        $rows = UnitHour::query()->where('unit_id', $unit->id)->orderBy('weekday')->orderBy('start_min')->get();

        return self::week(fn (int $d) => array_values($rows->where('weekday', $d)->map(fn (UnitHour $h) => self::interval($h->start_min, $h->end_min))->all()));
    }

    /** @return list<array{weekday: int, label: string, work: list<array{start: string, end: string}>, breaks: list<array{start: string, end: string}>}> */
    public static function forProfessional(Professional $professional, Unit $unit): array
    {
        $rows = WorkSchedule::query()->where('professional_id', $professional->id)->where('unit_id', $unit->id)
            ->orderBy('weekday')->orderBy('start_min')->get();
        $out = [];
        foreach (range(0, 6) as $d) {
            $day = $rows->where('weekday', $d);
            $out[] = [
                'weekday' => $d,
                'label' => WeekIntervals::WEEKDAYS[$d],
                'work' => array_values($day->where('kind', WorkSchedule::WORK)->map(fn (WorkSchedule $w) => self::interval($w->start_min, $w->end_min))->all()),
                'breaks' => array_values($day->where('kind', WorkSchedule::BREAK)->map(fn (WorkSchedule $w) => self::interval($w->start_min, $w->end_min))->all()),
            ];
        }

        return $out;
    }

    /** @param  list<array<string, mixed>>  $week */
    public static function summary(array $week): string
    {
        $parts = [];
        foreach ($week as $day) {
            /** @var list<array{start: string, end: string}> $intervals */
            $intervals = $day['intervals'] ?? $day['work'] ?? [];
            $text = $intervals === [] ? 'fechado' : implode(', ', array_map(fn ($i) => "{$i['start']}–{$i['end']}", $intervals));
            $parts[] = mb_substr((string) $day['label'], 0, 3).' '.$text;
        }

        return implode('; ', $parts);
    }

    /** @return array{start: string, end: string} */
    private static function interval(int $start, int $end): array
    {
        return ['start' => MinuteOfDay::format($start), 'end' => MinuteOfDay::format($end)];
    }

    /**
     * @param  callable(int): list<array{start: string, end: string}>  $intervals
     * @return list<array{weekday: int, label: string, intervals: list<array{start: string, end: string}>}>
     */
    private static function week(callable $intervals): array
    {
        $out = [];
        foreach (range(0, 6) as $d) {
            $out[] = ['weekday' => $d, 'label' => WeekIntervals::WEEKDAYS[$d], 'intervals' => $intervals($d)];
        }

        return $out;
    }
}
