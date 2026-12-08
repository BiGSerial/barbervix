<?php

namespace App\Domain\Offline;

/** Evento offline sendo reaplicado agora (marca a auditoria como "registrado offline", O11). */
final class OfflineReplay
{
    private ?string $eventId = null;

    public function eventId(): ?string
    {
        return $this->eventId;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function during(string $eventId, callable $callback): mixed
    {
        $previous = $this->eventId;
        $this->eventId = $eventId;
        try {
            return $callback();
        } finally {
            $this->eventId = $previous;
        }
    }
}
