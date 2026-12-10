<?php

namespace App\Domain\Reports;

use App\Models\Appointment;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Unit;
use App\Models\Visit;
use Carbon\CarbonImmutable;

/**
 * Relatório de atendimento (1.26): quanto o cliente espera e quanto dura cada atendimento.
 *
 * Espera conta a partir da referência: chegada (encaixe) ou o maior entre chegada e horário marcado
 * (agendado que chegou cedo não "espera" antes da hora). Até a chamada (TV/app) e até o início.
 * Duração: início → fim. Por serviço, só atendimentos de um serviço (combos aparecem à parte).
 * Mediana e percentil 90 em vez de média sozinha: alguns casos extremos não distorcem a leitura.
 */
final class AttendanceReport
{
    public const MAX_DAYS = 92;

    /** @return array<string, mixed> */
    public static function run(Unit $unit, string $from, string $to): array
    {
        $tz = $unit->timezone;
        $start = CarbonImmutable::parse($from, $tz)->startOfDay()->utc();
        $end = CarbonImmutable::parse($to, $tz)->endOfDay()->utc();
        $visits = Visit::query()->where('unit_id', $unit->id)->whereBetween('checked_in_at', [$start, $end])->get();
        $appointments = Appointment::query()->whereIn('id', $visits->pluck('appointment_id')->filter()->unique()->values())->pluck('starts_at', 'id');
        $services = Service::query()->pluck('name', 'id');
        $pros = Professional::query()->pluck('display_name', 'id');
        $target = $unit->wait_target_minutes;

        $waitsCall = $waitsStart = $durations = [];
        $byService = $byPro = $byDay = [];
        $done = $missed = $left = 0;
        foreach ($visits as $v) {
            match ($v->status) {
                Visit::DONE => $done++, Visit::MISSED => $missed++, Visit::LEFT => $left++, default => null
            };
            $reference = CarbonImmutable::instance($v->checked_in_at);
            if ($v->appointment_id !== null && isset($appointments[$v->appointment_id])) {
                $scheduled = CarbonImmutable::parse($appointments[$v->appointment_id]);
                $reference = $scheduled->greaterThan($reference) ? $scheduled : $reference;
            }
            $day = CarbonImmutable::instance($v->checked_in_at)->setTimezone($tz)->toDateString();
            $byDay[$day] ??= ['waits' => [], 'done' => 0];
            if ($v->called_at !== null) {
                $waitsCall[] = max(0, $reference->diffInSeconds(CarbonImmutable::instance($v->called_at), false)) / 60;
            }
            if ($v->started_at !== null) {
                $wait = max(0, $reference->diffInSeconds(CarbonImmutable::instance($v->started_at), false)) / 60;
                $waitsStart[] = $wait;
                $byDay[$day]['waits'][] = $wait;
                if ($v->professional_id !== null) {
                    $byPro[$v->professional_id]['waits'][] = $wait;
                }
            }
            if ($v->status === Visit::DONE && $v->started_at !== null && $v->finished_at !== null) {
                $minutes = max(0, CarbonImmutable::instance($v->started_at)->diffInSeconds(CarbonImmutable::instance($v->finished_at), false)) / 60;
                $durations[] = $minutes;
                $ids = $v->service_ids ?? [];
                $key = count($ids) === 1 ? (string) ($services[$ids[0]] ?? 'Serviço') : 'Combos: '.implode(' + ', array_map(fn ($id) => (string) ($services[$id] ?? '?'), $ids));
                $byService[$key][] = $minutes;
                if ($v->professional_id !== null) {
                    $byPro[$v->professional_id]['durations'][] = $minutes;
                }
                $byDay[$day]['done']++;
            }
        }
        ksort($byDay);
        $within = count(array_filter($waitsStart, fn ($w) => $w <= $target));

        return [
            'target_minutes' => $target,
            'totals' => [
                'visits' => $visits->count(), 'done' => $done, 'missed' => $missed, 'left' => $left,
                'wait_to_call' => self::stats($waitsCall), 'wait_to_start' => self::stats($waitsStart), 'duration' => self::stats($durations),
                'within_target' => count($waitsStart) > 0 ? self::pct($within, count($waitsStart)) : null,
            ],
            'services' => collect($byService)->map(fn ($d, $name) => ['name' => (string) $name, 'count' => count($d)] + self::stats($d))->sortByDesc('count')->values()->all(),
            'professionals' => collect($byPro)->map(fn ($d, $id) => [
                'name' => (string) ($pros[$id] ?? '—'), 'count' => count($d['durations'] ?? []),
                'minutes_in_service' => (int) round(array_sum($d['durations'] ?? [])),
                'duration' => self::stats($d['durations'] ?? []), 'wait' => self::stats($d['waits'] ?? []),
            ])->sortByDesc('count')->values()->all(),
            'days' => collect($byDay)->map(fn ($d, $day) => [
                'date' => CarbonImmutable::parse((string) $day)->format('d/m'), 'done' => $d['done'], 'wait' => self::stats($d['waits']),
                'within_target' => count($d['waits']) > 0 ? self::pct(count(array_filter($d['waits'], fn ($w) => $w <= $target)), count($d['waits'])) : null,
            ])->values()->all(),
        ];
    }

    /**
     * @param  list<float|int>  $values  minutos
     * @return array{count: int, avg: int|null, median: int|null, p90: int|null}
     */
    public static function stats(array $values): array
    {
        if ($values === []) {
            return ['count' => 0, 'avg' => null, 'median' => null, 'p90' => null];
        }
        sort($values);
        $n = count($values);
        $at = fn (float $p) => (int) round($values[(int) min($n - 1, max(0, (int) ceil($p * $n) - 1))]);

        return ['count' => $n, 'avg' => (int) round(array_sum($values) / $n), 'median' => $at(0.5), 'p90' => $at(0.9)];
    }

    private static function pct(int $part, int $total): string
    {
        return number_format($part * 100 / $total, 0, ',', '.').'%';
    }
}
