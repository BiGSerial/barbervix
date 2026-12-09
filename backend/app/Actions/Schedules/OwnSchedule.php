<?php

namespace App\Actions\Schedules;

use App\Actions\Queue\CloseQueue;
use App\Audit\AuditLogger;
use App\Domain\Agenda\AgendaAccess;
use App\Domain\Agenda\Availability;
use App\Domain\Queue\QueueClosures;
use App\Exceptions\BusinessRuleException;
use App\Models\Appointment;
use App\Models\ExtraHour;
use App\Models\Professional;
use App\Models\TimeBlock;
use App\Models\Unit;
use App\Models\UnitHour;
use App\Models\WorkSchedule;
use App\Support\Realtime;
use App\Support\Tenancy\TenantContext;
use App\Support\Time\Intervals;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Meus horários (1.19, H1–H11, H17–H18): bloquear, encerrar o dia e horário extra do próprio barbeiro.
 * O profissional sempre vem do vínculo do acesso, nunca do cliente (H1).
 */
final class OwnSchedule
{
    /** Até quantos dias à frente o barbeiro mexe sozinho (H3, H8). */
    public const DAYS_AHEAD = 60;

    public function __construct(
        private readonly AgendaAccess $agenda,
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
        private readonly CloseQueue $queue,
    ) {}

    public function professional(): Professional
    {
        $id = $this->agenda->ownProfessionalId();
        $professional = $id === null ? null : Professional::query()->with('units')->whereKey($id)->where('status', Professional::STATUS_ACTIVE)->first();

        return $professional ?? throw new BusinessRuleException('no_professional', 'Seu acesso não tem um cadastro de profissional. Fale com a gerência.', 403);
    }

    /** H2: unidade em que ele atende e que o acesso alcança. */
    public function unit(Professional $professional, ?string $unitId): Unit
    {
        $unit = $unitId === null
            ? $professional->units->sortBy('name')->first(fn (Unit $u) => $u->status === Unit::STATUS_ACTIVE && $this->context->canAccessUnit($u))
            : $professional->units->first(fn (Unit $u) => $u->id === $unitId && $u->status === Unit::STATUS_ACTIVE && $this->context->canAccessUnit($u));

        return $unit ?? throw new BusinessRuleException('unit_not_found', 'Unidade não encontrada entre as suas.');
    }

    public function createBlock(Professional $professional, Unit $unit, string $date, string $start, string $end, ?string $note, string $actorId): TimeBlock
    {
        [$from, $to] = $this->period($unit, $date, $start, $end);
        $this->assertNoAppointments($professional, $from, $to, $unit);

        return DB::transaction(function () use ($professional, $unit, $from, $to, $note, $actorId) {
            $block = TimeBlock::create([
                'kind' => 'block', 'professional_id' => $professional->id, 'starts_at' => $from->utc(), 'ends_at' => $to->utc(),
                'all_day' => false, 'note' => $note === null ? null : (trim($note) ?: null), 'created_by' => $actorId, 'source' => 'self',
            ]);
            $this->audit->record('time_block.created', $block, null, $this->describeBlock($block), $unit->id);
            $this->changed($professional);

            return $block;
        });
    }

    /** H5: só os próprios bloqueios (origem self) que ainda não terminaram. */
    public function deleteBlock(Professional $professional, string $blockId): void
    {
        $block = TimeBlock::query()->whereKey($blockId)->where('professional_id', $professional->id)->where('source', 'self')
            ->where('ends_at', '>', now())->first()
            ?? throw new BusinessRuleException('block_not_found', 'Bloqueio não encontrado entre os seus.', 404);
        DB::transaction(function () use ($block, $professional) {
            $this->audit->record('time_block.deleted', $block, $this->describeBlock($block), null);
            $block->delete();
            $this->changed($professional);
        });
    }

    /** H6: bloqueia de agora até o fim do dia e encerra a fila dele. Quem já está marcado continua. */
    public function closeDay(Professional $professional, Unit $unit, string $actorId): void
    {
        $now = CarbonImmutable::now();
        $dayEnd = $now->setTimezone($unit->timezone)->startOfDay()->addDay();
        DB::transaction(function () use ($professional, $unit, $actorId, $now, $dayEnd) {
            if ($this->closeDayBlock($professional, $unit) === null) {
                $block = TimeBlock::create([
                    'kind' => 'block', 'professional_id' => $professional->id, 'unit_id' => $unit->id,
                    'starts_at' => $now->startOfMinute()->utc(), 'ends_at' => $dayEnd->utc(), 'all_day' => false,
                    'note' => 'Dia encerrado', 'created_by' => $actorId, 'source' => 'close_day',
                ]);
                $this->audit->record('time_block.created', $block, null, $this->describeBlock($block), $unit->id);
            }
            $this->queue->close($unit, $professional, $actorId);
            $this->changed($professional);
        });
    }

    /** H7: reabre o dia (remove o bloqueio de hoje e reabre a fila). */
    public function reopenDay(Professional $professional, Unit $unit, string $actorId): void
    {
        DB::transaction(function () use ($professional, $unit, $actorId) {
            $block = $this->closeDayBlock($professional, $unit)
                ?? throw new BusinessRuleException('day_not_closed', 'O seu dia não está encerrado.', 409);
            $this->audit->record('time_block.deleted', $block, $this->describeBlock($block), null, $unit->id);
            $block->delete();
            if (QueueClosures::today($unit)->professionalClosed($professional->id)) {
                $this->queue->reopen($unit, $professional, $actorId);
            }
            $this->changed($professional);
        });
    }

    public function dayClosed(Professional $professional, Unit $unit): bool
    {
        return $this->closeDayBlock($professional, $unit) !== null;
    }

    public function createExtra(Professional $professional, Unit $unit, string $date, string $start, string $end, string $actorId): ExtraHour
    {
        [$from, $to] = $this->period($unit, $date, $start, $end);
        $dayStart = Availability::dayStart($unit, $date);
        $s = Availability::parseTime($start);
        $e = Availability::parseTime($end);
        $weekday = $dayStart->dayOfWeek;

        $open = UnitHour::query()->where('unit_id', $unit->id)->where('weekday', $weekday)->get()
            ->map(fn (UnitHour $h) => [$h->start_min, $h->end_min])->values()->all();
        $open = array_values($open);
        if (! Intervals::contains($open, $s, $e)) {
            throw new BusinessRuleException('outside_unit_hours', $open === []
                ? "{$unit->name} não abre neste dia. O horário de funcionamento é definido pela gerência."
                : "O horário extra precisa caber no horário de funcionamento de {$unit->name}.", 422);
        }
        $work = WorkSchedule::query()->where('professional_id', $professional->id)->where('weekday', $weekday)->where('kind', WorkSchedule::WORK)->get()
            ->map(fn (WorkSchedule $w) => [$w->start_min, $w->end_min])->values()->all();
        $work = array_values($work);
        if (Intervals::overlapsAny($work, $s, $e)) {
            throw new BusinessRuleException('overlaps_work', 'Esse horário já faz parte do seu expediente. Escolha um horário antes ou depois dele.', 422);
        }

        try {
            return DB::transaction(function () use ($professional, $unit, $from, $to, $actorId) {
                $extra = DB::transaction(fn () => ExtraHour::create([
                    'professional_id' => $professional->id, 'unit_id' => $unit->id, 'starts_at' => $from->utc(), 'ends_at' => $to->utc(), 'created_by' => $actorId,
                ]));
                $this->audit->record('extra_hours.created', $extra, null, $this->describeExtra($extra, $unit), $unit->id);
                $this->changed($professional);

                return $extra;
            });
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'extra_hours_no_overlap')) {
                throw new BusinessRuleException('overlaps_extra', 'Você já tem um horário extra nesse período.', 422);
            }
            throw $e;
        }
    }

    /** H10: remove o extra se não houver agendamento dentro dele. */
    public function deleteExtra(Professional $professional, string $extraId): void
    {
        $extra = ExtraHour::query()->with('unit')->whereKey($extraId)->where('professional_id', $professional->id)->where('ends_at', '>', now())->first()
            ?? throw new BusinessRuleException('extra_not_found', 'Horário extra não encontrado entre os seus.', 404);
        $this->assertNoAppointments($professional, CarbonImmutable::instance($extra->starts_at), CarbonImmutable::instance($extra->ends_at), $extra->unit);
        DB::transaction(function () use ($extra, $professional) {
            $this->audit->record('extra_hours.deleted', $extra, $this->describeExtra($extra, $extra->unit), null, $extra->unit_id);
            $extra->delete();
            $this->changed($professional);
        });
    }

    /**
     * Agendamentos ativos do profissional no período.
     *
     * @return Collection<int, Appointment>
     */
    public static function appointmentsIn(string $professionalId, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return Appointment::query()->with('unit')->where('professional_id', $professionalId)->where('status', Appointment::SCHEDULED)
            ->where('starts_at', '<', $to)->where('blocked_until', '>', $from)->orderBy('starts_at')->get();
    }

    /** H4, H10, H13: nunca cancela cliente sem ninguém ver. */
    public static function assertNoAppointments(Professional $professional, CarbonImmutable $from, CarbonImmutable $to, ?Unit $unit = null): void
    {
        $found = self::appointmentsIn($professional->id, $from, $to);
        if ($found->isEmpty()) {
            return;
        }
        $multiDay = $from->diffInHours($to) > 24;
        $times = $found->take(5)->map(function (Appointment $a) use ($unit, $multiDay) {
            $at = CarbonImmutable::instance($a->starts_at)->setTimezone(($unit ?? $a->unit)->timezone);

            return $at->format($multiDay ? 'd/m H:i' : 'H:i');
        })->implode(', ');
        $n = $found->count();
        throw new BusinessRuleException('has_appointments', ($n === 1 ? 'Há 1 cliente agendado' : "Há {$n} clientes agendados")
            ." nesse período ({$times}). Remarque com a recepção antes.", 409);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function period(Unit $unit, string $date, string $start, string $end): array
    {
        $dayStart = Availability::dayStart($unit, $date);
        $today = CarbonImmutable::now()->setTimezone($unit->timezone)->startOfDay();
        if ($dayStart->lessThan($today)) {
            throw new BusinessRuleException('past_period', 'Escolha hoje ou um dia à frente.', 422);
        }
        if ($dayStart->greaterThan($today->addDays(self::DAYS_AHEAD))) {
            throw new BusinessRuleException('too_far', 'Dá para marcar até '.self::DAYS_AHEAD.' dias à frente.', 422);
        }
        $s = Availability::parseTime($start);
        $e = Availability::parseTime($end);
        if ($e <= $s) {
            throw new BusinessRuleException('invalid_period', 'O fim precisa ser depois do início.', 422);
        }
        $from = $dayStart->addMinutes($s);
        $to = $dayStart->addMinutes($e);
        $now = CarbonImmutable::now()->startOfMinute();
        if ($to->lessThanOrEqualTo($now)) {
            throw new BusinessRuleException('past_period', 'Esse horário já passou.', 422);
        }

        return [$from->lessThan($now) ? $now : $from, $to]; // H3: não começa no passado
    }

    private function closeDayBlock(Professional $professional, Unit $unit): ?TimeBlock
    {
        $dayStart = CarbonImmutable::now()->setTimezone($unit->timezone)->startOfDay();

        return TimeBlock::query()->where('professional_id', $professional->id)->where('unit_id', $unit->id)->where('source', 'close_day')
            ->where('starts_at', '>=', $dayStart)->where('starts_at', '<', $dayStart->addDay())->first();
    }

    private function changed(Professional $professional): void
    {
        foreach ($professional->units as $unit) {
            Realtime::changed($unit->id, 'agenda');
            Realtime::changed($unit->id, 'queue');
        }
    }

    /** @return array<string, mixed> */
    private function describeBlock(TimeBlock $b): array
    {
        return [
            'kind' => TimeBlock::label($b->kind),
            'source' => ['self' => 'Pelo próprio barbeiro', 'close_day' => 'Encerrou o dia', 'time_off' => 'Pedido de folga aprovado', 'staff' => 'Gerência'][$b->source] ?? $b->source,
            'starts_at' => $b->starts_at->toIso8601String(),
            'ends_at' => $b->ends_at->toIso8601String(),
            'professional_id' => $b->professional_id,
        ];
    }

    /** @return array<string, mixed> */
    private function describeExtra(ExtraHour $e, Unit $unit): array
    {
        return ['unit' => $unit->name, 'starts_at' => $e->starts_at->toIso8601String(), 'ends_at' => $e->ends_at->toIso8601String(), 'professional_id' => $e->professional_id];
    }
}
