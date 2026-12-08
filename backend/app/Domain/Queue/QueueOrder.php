<?php

namespace App\Domain\Queue;

use App\Models\Unit;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Ordem da fila (P8): agendados cujo horário chegou, pelo horário; depois os demais por chegada.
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
            ->orderByRaw('CASE WHEN appointments.starts_at IS NOT NULL AND appointments.starts_at <= ? THEN 0 ELSE 1 END', [$due])
            ->orderByRaw('CASE WHEN appointments.starts_at IS NOT NULL AND appointments.starts_at <= ? THEN appointments.starts_at END', [$due])
            ->orderBy('visits.checked_in_at')
            ->orderBy('visits.id') // desempate estável: UUID v7 segue a ordem de criação
            ->select('visits.*');
    }

    /** Próximo da fila para o profissional, travado para esta transação (P9). */
    public static function nextFor(Unit $unit, string $professionalId): ?string
    {
        $query = self::waiting($unit, $professionalId)->limit(1);
        $sql = $query->toBase()->select('visits.id')->toSql().' FOR UPDATE OF visits SKIP LOCKED';
        $row = DB::selectOne($sql, $query->getBindings());

        return $row?->id;
    }
}
