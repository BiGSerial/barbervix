<?php

namespace App\Actions\Queue;

use App\Audit\AuditLogger;
use App\Domain\Queue\QueueClosures;
use App\Exceptions\BusinessRuleException;
use App\Models\Professional;
use App\Models\QueueClosure;
use App\Models\Unit;
use App\Support\Realtime;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Encerrar e reabrir a fila do dia, da unidade ou de um barbeiro (1.18, F1–F5). */
final class CloseQueue
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function close(Unit $unit, ?Professional $professional, string $actorId): QueueClosure
    {
        return DB::transaction(function () use ($unit, $professional, $actorId) {
            $date = QueueClosures::businessDate($unit);
            $existing = $this->open($unit, $professional, $date);
            if ($existing !== null) {
                return $existing; // F4: encerrar de novo devolve o mesmo
            }
            try {
                $closure = DB::transaction(fn () => QueueClosure::create([
                    'unit_id' => $unit->id,
                    'professional_id' => $professional?->id,
                    'business_date' => $date,
                    'closed_at' => now(),
                    'closed_by' => $actorId,
                ]));
            } catch (UniqueConstraintViolationException) {
                return $this->open($unit, $professional, $date) ?? throw new BusinessRuleException('queue_closed', 'A fila já foi encerrada.', 409);
            }
            $this->changed($unit);
            $this->audit->record('queue.closed', $closure, null, ['scope' => $professional->display_name ?? 'Unidade'], $unit->id);

            return $closure;
        });
    }

    public function reopen(Unit $unit, ?Professional $professional, string $actorId): void
    {
        DB::transaction(function () use ($unit, $professional, $actorId) {
            $closure = $this->open($unit, $professional, QueueClosures::businessDate($unit), lock: true)
                ?? throw new BusinessRuleException('queue_not_closed', 'Esta fila não está encerrada.', 409);
            $closure->forceFill(['reopened_at' => now(), 'reopened_by' => $actorId])->save();
            $this->changed($unit);
            $this->audit->record('queue.reopened', $closure, null, ['scope' => $professional->display_name ?? 'Unidade'], $unit->id);
        });
    }

    private function open(Unit $unit, ?Professional $professional, string $date, bool $lock = false): ?QueueClosure
    {
        return QueueClosure::query()->where('unit_id', $unit->id)
            ->where('professional_id', $professional?->id)
            ->whereDate('business_date', $date)->whereNull('reopened_at')
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    private function changed(Unit $unit): void
    {
        Realtime::changed($unit->id, 'queue');
        Realtime::changed($unit->id, 'agenda');
    }
}
