<?php

namespace App\Domain\Ledger;

use App\Domain\Closing\ClosingScope;
use App\Exceptions\BusinessRuleException;
use App\Models\PeriodClosing;
use App\Models\Unit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Bloqueio de competência encerrada (1.29). Ponto único consultado pelo FinancialRecorder e pelas
 * operações que mudam fatos de um mês: um mês encerrado não recebe lançamento novo naquela
 * competência nem liquidação datada nele. Liquidar hoje uma obrigação antiga continua permitido.
 *
 * Concorrência: cada lançamento toma a trava compartilhada do mês (advisory lock) até o fim da
 * transação; o encerramento toma a exclusiva. Assim a fotografia não perde um lançamento em corrida.
 */
class PeriodGuard
{
    public function assertOpen(Unit $unit, ?string $competence, ?string $settledOn): void
    {
        foreach (array_unique(array_filter([$competence, $settledOn])) as $date) {
            $month = substr($date, 0, 7).'-01';
            if (DB::transactionLevel() > 0) {
                DB::select('SELECT pg_advisory_xact_lock_shared(hashtext(?))', [ClosingScope::lockKey($unit->organization_id, $unit->fiscal_entity_id, $month)]);
            }
            if (! $this->isOpen($unit, $month)) {
                throw new BusinessRuleException('period_closed', 'O mês '.CarbonImmutable::parse($month)->format('m/Y').' está encerrado. Lance o ajuste no mês atual ou peça ao proprietário para reabrir.', 409);
            }
        }
    }

    public function isOpen(Unit $unit, string $date): bool
    {
        return ! PeriodClosing::query()->withoutGlobalScope('organization')->where('organization_id', $unit->organization_id)
            ->where(fn ($q) => $unit->fiscal_entity_id !== null ? $q->where('fiscal_entity_id', $unit->fiscal_entity_id) : $q->whereNull('fiscal_entity_id'))
            ->whereDate('competence', substr($date, 0, 7).'-01')->whereIn('status', PeriodClosing::LOCKED)->exists();
    }

    /** A data pedida se o mês dela está aberto; senão, hoje no fuso da unidade. */
    public function firstOpenDate(Unit $unit, string $date): string
    {
        return $this->isOpen($unit, $date) ? substr($date, 0, 10) : CarbonImmutable::now()->setTimezone($unit->timezone)->toDateString();
    }
}
