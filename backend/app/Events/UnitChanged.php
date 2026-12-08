<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Algo mudou na fila ou na agenda da unidade (regra T6 da 1.5).
 * Sem dados pessoais: os aparelhos buscam o estado de novo pela API.
 */
final class UnitChanged implements ShouldBroadcastNow
{
    /** @param  'queue'|'agenda'  $scope */
    public function __construct(public readonly string $unitId, public readonly string $scope) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel("queue.{$this->unitId}")];
        if ($this->scope === 'queue') {
            $channels[] = new PrivateChannel("display.{$this->unitId}");
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return "{$this->scope}.changed";
    }

    /** @return array{unit_id: string} */
    public function broadcastWith(): array
    {
        return ['unit_id' => $this->unitId];
    }
}
