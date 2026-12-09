<?php

namespace App\Domain\Agenda;

use App\Models\Appointment;
use App\Models\ExtraHour;
use App\Models\Professional;
use App\Models\TimeBlock;
use App\Models\Unit;
use App\Models\WorkSchedule;
use App\Support\Time\Intervals;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * O dia de um profissional numa unidade, em minutos desde a meia-noite local
 * (fuso da unidade): expediente, pausas, bloqueios e agendamentos ativos.
 *
 * @phpstan-import-type Range from Intervals
 */
final class ProfessionalDay
{
    /**
     * @param  list<Range>  $work
     * @param  list<Range>  $breaks
     * @param  list<array{0: int, 1: int, 2: TimeBlock}>  $blocks
     * @param  Collection<int, Appointment>  $appointments  ativos, de qualquer unidade
     */
    private function __construct(
        public readonly Professional $professional,
        public readonly Unit $unit,
        public readonly CarbonImmutable $dayStart,
        public readonly array $work,
        public readonly array $breaks,
        public readonly array $blocks,
        public readonly Collection $appointments,
    ) {}

    public static function load(Professional $professional, Unit $unit, CarbonImmutable $dayStart): self
    {
        $dayEnd = $dayStart->addDay();
        $weekday = $dayStart->dayOfWeek;

        $schedule = WorkSchedule::query()->where('professional_id', $professional->id)
            ->where('unit_id', $unit->id)->where('weekday', $weekday)->get();
        $pick = fn (string $kind) => array_values($schedule->where('kind', $kind)
            ->map(fn (WorkSchedule $w) => [$w->start_min, $w->end_min])->all());

        // Bloqueios do profissional (em qualquer unidade) e da unidade inteira.
        $blocks = array_values(TimeBlock::query()
            ->where('starts_at', '<', $dayEnd)->where('ends_at', '>', $dayStart)
            ->where(fn ($q) => $q->where('professional_id', $professional->id)
                ->orWhere(fn ($u) => $u->where('unit_id', $unit->id)->whereNull('professional_id')->whereNull('station_id')))
            ->get()
            ->map(fn (TimeBlock $b) => [
                self::minute($dayStart, CarbonImmutable::instance($b->starts_at)),
                self::minute($dayStart, CarbonImmutable::instance($b->ends_at)),
                $b,
            ])->all());

        $appointments = Appointment::query()->with(['client', 'items', 'unit', 'visit', 'professional'])
            ->where('professional_id', $professional->id)->whereIn('status', [Appointment::SCHEDULED, Appointment::COMPLETED])
            ->where('starts_at', '<', $dayEnd)->where('blocked_until', '>', $dayStart)
            ->orderBy('starts_at')->get();

        // Horário extra daquele dia soma-se ao expediente (1.19, H11).
        $extra = ExtraHour::query()->where('professional_id', $professional->id)->where('unit_id', $unit->id)
            ->where('starts_at', '<', $dayEnd)->where('ends_at', '>', $dayStart)->get()
            ->map(fn (ExtraHour $e) => [self::minute($dayStart, CarbonImmutable::instance($e->starts_at)), self::minute($dayStart, CarbonImmutable::instance($e->ends_at))])
            ->all();
        $work = $extra === [] ? $pick(WorkSchedule::WORK) : Intervals::merge([...$pick(WorkSchedule::WORK), ...array_values($extra)]);

        return new self($professional, $unit, $dayStart, $work, $pick(WorkSchedule::BREAK), $blocks, $appointments);
    }

    /** Minutos desde a meia-noite local, limitado ao dia (0–1440). */
    public static function minute(CarbonImmutable $dayStart, CarbonImmutable $moment): int
    {
        $diff = (int) floor($dayStart->diffInMinutes($moment, false));

        return max(0, min(1440, $diff));
    }

    /**
     * Onde dá para atender: expediente menos pausas e bloqueios.
     *
     * @return list<Range>
     */
    public function bookable(): array
    {
        return Intervals::subtract($this->work, [...$this->breaks, ...array_map(fn ($b) => [$b[0], $b[1]], $this->blocks)]);
    }

    /**
     * Ocupação por agendamentos (início até fim + intervalo).
     *
     * @return list<Range>
     */
    public function busy(?string $ignoreAppointmentId = null): array
    {
        return array_values($this->appointments
            ->reject(fn (Appointment $a) => $a->id === $ignoreAppointmentId)
            ->map(fn (Appointment $a) => [
                self::minute($this->dayStart, CarbonImmutable::instance($a->starts_at)),
                self::minute($this->dayStart, CarbonImmutable::instance($a->blocked_until)),
            ])->all());
    }

    /**
     * Horários de início válidos (regra D3).
     *
     * @return list<int>
     */
    public function slots(int $duration, int $buffer, int $step, CarbonImmutable $now, ?string $ignoreAppointmentId = null): array
    {
        $bookable = $this->bookable();
        $busy = $this->busy($ignoreAppointmentId);
        $earliest = $now->greaterThan($this->dayStart) ? self::minute($this->dayStart, $now) : 0;
        $out = [];
        for ($s = 0; $s + $duration <= 1440; $s += $step) {
            if ($s < $earliest) {
                continue;
            }
            if (Intervals::contains($bookable, $s, $s + $duration) && ! Intervals::overlapsAny($busy, $s, $s + $duration + $buffer)) {
                $out[] = $s;
            }
        }

        return $out;
    }

    public function at(int $minute): CarbonImmutable
    {
        return $this->dayStart->addMinutes($minute);
    }
}
