<?php

namespace App\Domain\Queue;

use App\Models\Unit;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Ordem da fila (1.18b, R2): primeiro quem tem prioridade (agendado no prazo ou dada pela recepção),
 * por `priority_at`; com `from_start`, só depois que o horário chegou. Depois os demais por chegada.
 * Única fonte da ordem: a interface só exibe a posição que vem daqui.
 */
final class QueueOrder
{
    /** Margem para considerar que o horário do agendado "chegou". */
    public const ARRIVED_MARGIN_MIN = 5;

    /** @return Builder<Visit> */
    public static function waiting(Unit $unit, ?string $professionalId = null, ?CarbonImmutable $now = null): Builder
    {
        $now ??= CarbonImmutable::now();
        $dayStart = $now->setTimezone($unit->timezone)->startOfDay();
        $due = $now->addMinutes(self::ARRIVED_MARGIN_MIN)->toIso8601String();

        return Visit::query()
            ->leftJoin('appointments', 'appointments.id', '=', 'visits.appointment_id')
            ->where('visits.unit_id', $unit->id)
            ->where('visits.status', Visit::WAITING)
            ->where('visits.checked_in_at', '>=', $dayStart)
            ->when($professionalId !== null, fn ($q) => $q->where(fn ($w) => $w
                ->where('visits.preferred_professional_id', $professionalId)->orWhereNull('visits.preferred_professional_id')))
            ->when($unit->appointment_priority === 'from_start',
                fn ($q) => $q
                    ->orderByRaw('CASE WHEN visits.priority_at IS NOT NULL AND visits.priority_at <= ? THEN 0 ELSE 1 END', [$due])
                    ->orderByRaw('CASE WHEN visits.priority_at IS NOT NULL AND visits.priority_at <= ? THEN visits.priority_at END', [$due]),
                fn ($q) => $q
                    ->orderByRaw('CASE WHEN visits.priority_at IS NOT NULL THEN 0 ELSE 1 END')
                    ->orderBy('visits.priority_at'))
            ->orderBy('visits.checked_in_at')
            ->orderBy('visits.id') // desempate estável: UUID v7 segue a ordem de criação
            ->select('visits.*');
    }

    /** A passagem está no grupo da prioridade agora? (mesma regra do SQL acima) */
    public static function hasPriority(Unit $unit, Visit $visit, CarbonImmutable $now): bool
    {
        if ($visit->priority_at === null) {
            return false;
        }

        return $unit->appointment_priority !== 'from_start'
            || CarbonImmutable::instance($visit->priority_at)->lessThanOrEqualTo($now->addMinutes(self::ARRIVED_MARGIN_MIN));
    }

    /**
     * Trava o primeiro ainda disponível entre os candidatos, na ordem dada (F13–F14):
     * se outro barbeiro pegou um deles, vale o seguinte.
     *
     * @param  list<string>  $candidates
     */
    public static function lockFirst(array $candidates): ?string
    {
        foreach ($candidates as $id) {
            $row = DB::selectOne("SELECT id FROM visits WHERE id = ? AND status = 'waiting' FOR UPDATE SKIP LOCKED", [$id]);
            if ($row !== null) {
                return $row->id;
            }
        }

        return null;
    }
}
