<?php

namespace App\Console\Commands;

use App\Domain\Ledger\ChartOfAccounts;
use App\Domain\Ledger\LedgerPostings;
use App\Models\Bill;
use App\Models\CashMovement;
use App\Models\CashSession;
use App\Models\CommissionEntry;
use App\Models\CommissionPayout;
use App\Models\LedgerEntry;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\ProfessionalAdjustment;
use App\Models\ProfessionalConsumption;
use App\Models\Tab;
use App\Models\Unit;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Preenche o registro financeiro (1.24b) a partir das operações anteriores a ele. Idempotente: as
 * chaves de evento são as mesmas das operações, então rodar de novo não duplica nada.
 *
 * Reconstrói o ESTADO VIGENTE (comandas pagas, comissões ativas, contas, vales, acertos e
 * reforços/sangrias); estornos anteriores à 1.24b aparecem como ausência do fato, não como par
 * lançamento/estorno. Limitação registrada em docs/etapa-1/1.24b-registro-financeiro.md.
 */
final class LedgerRebuild extends Command
{
    protected $signature = 'barbervix:ledger-rebuild {--organization= : só esta organização (id)}';

    protected $description = 'Preenche o registro financeiro com as operações anteriores (idempotente)';

    public function handle(LedgerPostings $postings, TenantContext $context): int
    {
        $total = 0;
        Tenancy::each(function (?Organization $tenant) use ($postings, $context, &$total) {
            $orgs = $tenant !== null ? collect([$tenant]) : Organization::query()->orderBy('created_at')->get();
            $orgs = $orgs->when($this->option('organization'), fn ($c, $id) => $c->where('id', $id));
            foreach ($orgs as $org) {
                $context->set($org, null);
                $before = LedgerEntry::query()->count();
                ChartOfAccounts::seedDefaults();
                $this->rebuild($postings);
                $total += LedgerEntry::query()->count() - $before;
                ChartOfAccounts::forget();
            }
        });
        $this->info("{$total} lançamento(s) criado(s).");

        return self::SUCCESS;
    }

    private function rebuild(LedgerPostings $postings): void
    {
        Tab::query()->with(['unit', 'items'])->where('status', Tab::PAID)->whereNotNull('paid_request_id')->orderBy('paid_at')
            ->each(function (Tab $tab) use ($postings) {
                $payments = Payment::query()->where('tab_id', $tab->id)->where('request_id', $tab->paid_request_id)->whereNull('reversal_of')->get();
                DB::transaction(fn () => $postings->tabPaid($tab, (string) $tab->paid_request_id, $payments));
            });
        CommissionEntry::query()->whereNull('reversal_of')->where('status', '!=', CommissionEntry::CANCELLED)
            ->whereNotIn('id', CommissionEntry::query()->whereNotNull('reversal_of')->select('reversal_of'))->orderBy('created_at')
            ->each(fn (CommissionEntry $e) => DB::transaction(fn () => $postings->commission($e)));
        Bill::query()->with('unit')->whereIn('status', [Bill::OPEN, Bill::PAID])->orderBy('created_at')->each(function (Bill $bill) use ($postings) {
            DB::transaction(function () use ($bill, $postings) {
                if (! LedgerEntry::query()->where('origin_type', 'bill')->where('origin_id', $bill->id)->exists()) {
                    $postings->billAccrued($bill);
                    if ($bill->status === Bill::PAID) {
                        $postings->billPaid($bill, ProfessionalConsumption::query()->where('bill_id', $bill->id)->get());
                    }
                }
            });
        });
        ProfessionalAdjustment::query()->where('status', '!=', ProfessionalConsumption::CANCELLED)->orderBy('created_at')
            ->each(fn (ProfessionalAdjustment $a) => DB::transaction(fn () => $postings->adjustment($a)));
        CommissionPayout::query()->where('status', '!=', CommissionPayout::CANCELLED)->orderBy('issued_at')
            ->each(fn (CommissionPayout $p) => DB::transaction(fn () => $postings->payout($p)));
        $billMovements = Bill::query()->whereNotNull('cash_movement_id')->select('cash_movement_id');
        CashMovement::query()->whereNotIn('id', $billMovements)->orderBy('created_at')->each(function (CashMovement $m) use ($postings) {
            $unit = Unit::query()->whereKey(CashSession::query()->whereKey($m->cash_session_id)->select('unit_id'))->firstOrFail();
            DB::transaction(fn () => $postings->cashMovement($m, $unit));
        });
    }
}
