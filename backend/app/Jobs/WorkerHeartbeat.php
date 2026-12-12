<?php

namespace App\Jobs;

use App\Domain\Monitoring\Heartbeat;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** 1.40 (M9): prova que o worker da fila está processando. */
final class WorkerHeartbeat implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        Heartbeat::beat('worker');
    }
}
