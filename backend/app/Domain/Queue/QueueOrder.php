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
