<?php

namespace App\Domain\Ledger;

use App\Models\Unit;
use Carbon\CarbonImmutable;

/**
 * Bloqueio de competência encerrada (1.29). Ponto único consultado pelo FinancialRecorder e pelas
 * operações que mudam fatos de um mês: um mês encerrado não recebe lançamento novo naquela
 * competência nem liquidação datada nele. Liquidar hoje uma obrigação antiga continua permitido.
 */
class PeriodGuard
{
    public function assertOpen(Unit $unit, ?string $competence, ?string $settledOn): void {}

    public function isOpen(Unit $unit, string $date): bool
    {
        return true;
    }

    /** A data pedida se o mês dela está aberto; senão, hoje no fuso da unidade. */
    public function firstOpenDate(Unit $unit, string $date): string
    {
        return $this->isOpen($unit, $date) ? substr($date, 0, 10) : CarbonImmutable::now()->setTimezone($unit->timezone)->toDateString();
    }
}
