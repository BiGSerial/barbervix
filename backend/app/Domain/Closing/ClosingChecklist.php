<?php

namespace App\Domain\Closing;

use App\Domain\Reports\ManagementReport;
use App\Models\Bill;
use App\Models\CashSession;
use App\Models\CommissionEntry;
use App\Models\Document;
use App\Models\FinancialAccount;
use App\Models\OfflineEvent;
use App\Models\StatementLine;
use App\Models\Tab;
use App\Support\Money;

/**
 * Checklist do encerramento (1.29). Bloqueios impedem encerrar; avisos ficam registrados na versão.
 * Contas a vencer corretamente registradas não bloqueiam.
 */
final class ClosingChecklist
{
    /** @return list<array{code: string, level: string, message: string, count: int}> nível: block, warn ou info */
    public static function run(ClosingScope $scope): array
    {
        $units = $scope->unitIds();
        $from = $scope->month->toDateString();
        $to = $scope->month->endOfMonth()->toDateString();
        $tz = $scope->units->first()->timezone ?? 'America/Sao_Paulo';
        $fromUtc = $scope->month->setTimezone($tz)->startOfMonth()->utc();
        $toUtc = $scope->month->setTimezone($tz)->endOfMonth()->utc();
        $items = [];
        $add = function (string $code, string $level, int $count, string $message) use (&$items) {
            if ($count > 0) {
                $items[] = ['code' => $code, 'level' => $level, 'message' => $message, 'count' => $count];
            }
        };

        $add('cash_open', 'block', CashSession::query()->whereIn('unit_id', $units)->where('status', CashSession::OPEN)->where('opened_at', '<=', $toUtc)->count(),
            'Caixa aberto com movimento deste mês: feche o caixa antes de encerrar.');
        $add('tabs_open', 'block', Tab::query()->whereIn('unit_id', $units)->whereIn('status', [Tab::OPEN, Tab::CLOSED])->whereBetween('business_date', [$from, $to])->count(),
            'Comandas do mês ainda não pagas nem canceladas.');
        $add('offline_pending', 'block', OfflineEvent::query()->whereIn('unit_id', $units)->whereBetween('received_at', [$fromUtc, $toUtc->addDays(7)])
            ->where(fn ($q) => $q->where('status', OfflineEvent::REJECTED)->orWhere('flagged', true))->whereNull('resolved_at')->count(),
            'Registros da contingência sem internet com divergência aguardando revisão.');
        $accounts = FinancialAccount::query()->whereIn('unit_id', $units)->pluck('id');
        $add('reconciliation_pending', 'block', StatementLine::query()->whereIn('financial_account_id', $accounts)->where('status', StatementLine::PENDING)->whereBetween('posted_on', [$from, $to])->count(),
            'Linhas do extrato importado ainda não conferidas nem ignoradas com motivo.');

        $report = new ManagementReport($units, $scope->month->format('Y-m'));
        foreach ($report->warnings() as $w) {
            if ($w['code'] !== 'open_bills') {
                $items[] = ['code' => $w['code'], 'level' => 'warn', 'message' => $w['message'], 'count' => 1];
            }
        }
        $paidBills = Bill::query()->whereIn('unit_id', $units)->where('status', Bill::PAID)->whereDate('competence', $from)->pluck('id');
        $withDoc = Document::query()->where('attachable_type', 'bill')->whereIn('attachable_id', $paidBills)->whereNull('discarded_at')->distinct()->pluck('attachable_id');
        $add('bills_without_document', 'warn', $paidBills->diff($withDoc)->count(), 'Contas pagas do mês sem comprovante anexado.');
        $add('commissions_unsettled', 'warn', CommissionEntry::query()->whereIn('unit_id', $units)->whereBetween('business_date', [$from, $to])
            ->where('status', '!=', CommissionEntry::CANCELLED)->whereNull('payout_id')->count(), 'Comissões do mês ainda sem acerto emitido.');
        $overdue = Bill::query()->whereIn('unit_id', $units)->where('status', Bill::OPEN)->where('due_on', '<=', $to);
        $add('bills_overdue', 'warn', (clone $overdue)->count(), 'Contas vencidas até o fim do mês ainda em aberto: '.Money::format((int) (clone $overdue)->sum('amount_cents')).'.');
        $upcoming = Bill::query()->whereIn('unit_id', $units)->where('status', Bill::OPEN)->whereDate('competence', $from)->where('due_on', '>', $to);
        $add('bills_upcoming', 'info', (clone $upcoming)->count(), 'Contas do mês com vencimento futuro (não impedem o encerramento).');
        if ($accounts->isNotEmpty() && ! StatementLine::query()->whereIn('financial_account_id', $accounts)->whereBetween('posted_on', [$from, $to])->exists()) {
            $items[] = ['code' => 'no_statement', 'level' => 'warn', 'message' => 'Nenhum extrato importado no mês para as contas bancárias.', 'count' => 1];
        }

        return $items;
    }

    /** @param  list<array{level: string}>  $items */
    public static function blocked(array $items): bool
    {
        return collect($items)->contains('level', 'block');
    }
}
