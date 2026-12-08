<?php

namespace App\Domain\Agenda;

use App\Domain\Queue\QueueClosures;
use App\Exceptions\BusinessRuleException;
use App\Models\Professional;
use App\Models\Unit;
use App\Support\Time\MinuteOfDay;
use Carbon\CarbonImmutable;

/** Disponibilidade de um dia numa unidade (regras D1–D6). Única fonte dos horários livres. */
final class Availability
{
    public const MAX_DAYS_AHEAD = 180;

    /** Início do dia local (fuso da unidade). */
    public static function dayStart(Unit $unit, string $date): CarbonImmutable
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, $unit->timezone);
        if (! $day) {
            throw new BusinessRuleException('invalid_date', 'Data inválida.');
        }

        return $day;
    }

    /**
     * Profissionais ativos da unidade, por nome.
     *
     * @return list<Professional>
     */
    public static function professionalsOf(Unit $unit, ?string $onlyId = null): array
    {
        return array_values(Professional::query()->where('status', Professional::STATUS_ACTIVE)
            ->whereHas('units', fn ($q) => $q->where('units.id', $unit->id))
            ->when($onlyId, fn ($q, $id) => $q->whereKey($id))
            ->orderBy('display_name')->get()->all());
    }

    /**
     * @return array{
     *     date: string,
     *     slot_interval_min: int,
     *     professionals: list<array{professional: Professional, items: list<array{service_id: string, name: string, price_cents: int, duration_min: int, buffer_min: int}>, duration_min: int, buffer_min: int, slots: list<int>, reason: string|null}>
     * }
     */
    public static function forDay(Unit $unit, string $date, ServiceSelection $selection, ?string $professionalId = null, ?string $ignoreAppointmentId = null, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $dayStart = self::dayStart($unit, $date);
        $tooFar = $dayStart->greaterThan($now->addDays(self::MAX_DAYS_AHEAD));
        $past = $dayStart->addDay()->lessThanOrEqualTo($now);

        // Fila encerrada hoje: não entra mais ninguém, nem por agendamento para hoje (1.18, F1–F2).
        $closures = $dayStart->toDateString() === QueueClosures::businessDate($unit, $now) ? QueueClosures::today($unit, $now) : null;

        $out = [];
        foreach (self::professionalsOf($unit, $professionalId) as $professional) {
            $items = $selection->forProfessional($professional);
            if ($items === null) {
                if ($professionalId !== null) {
                    $out[] = ['professional' => $professional, 'items' => [], 'duration_min' => 0, 'buffer_min' => 0, 'slots' => [], 'reason' => 'does_not_perform'];
                }

                continue;
            }
            $duration = array_sum(array_column($items, 'duration_min'));
            $buffer = max([0, ...array_column($items, 'buffer_min')]);
            $reason = null;
            $slots = [];
            if ($past) {
                $reason = 'past';
            } elseif ($tooFar) {
                $reason = 'too_far';
            } elseif ($closures !== null && ($closures->unitClosed() || $closures->professionalClosed($professional->id))) {
                $reason = 'queue_closed';
            } else {
                $day = ProfessionalDay::load($professional, $unit, $dayStart);
                if ($day->work === []) {
                    $reason = 'no_schedule';
                } else {
                    $slots = $day->slots($duration, $buffer, $unit->slot_interval_min, $now, $ignoreAppointmentId);
                    $reason = $slots === [] ? 'full' : null;
                }
            }
            $out[] = ['professional' => $professional, 'items' => $items, 'duration_min' => $duration, 'buffer_min' => $buffer, 'slots' => $slots, 'reason' => $reason];
        }

        return ['date' => $dayStart->toDateString(), 'slot_interval_min' => $unit->slot_interval_min, 'professionals' => $out];
    }

    public static function reasonLabel(?string $reason): ?string
    {
        return match ($reason) {
            null => null,
            'past' => 'Dia já passou.',
            'too_far' => 'Só é possível agendar até '.self::MAX_DAYS_AHEAD.' dias à frente.',
            'no_schedule' => 'Sem expediente neste dia.',
            'full' => 'Sem horário livre para este atendimento.',
            'does_not_perform' => 'Não faz algum dos serviços escolhidos.',
            'queue_closed' => 'Fila encerrada hoje.',
            default => $reason,
        };
    }

    /** "09:00" → minutos, validando o formato. */
    public static function parseTime(string $time): int
    {
        try {
            $minute = MinuteOfDay::parse($time);
        } catch (\InvalidArgumentException) {
            $minute = 1440;
        }
        if ($minute >= 1440) {
            throw new BusinessRuleException('invalid_time', 'Horário inválido.');
        }

        return $minute;
    }
}
