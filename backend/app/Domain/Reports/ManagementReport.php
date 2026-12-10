<?php

namespace App\Domain\Reports;

use App\Domain\Ledger\LedgerNature;
use App\Domain\Tabs\TabTotals;
use App\Models\Bill;
use App\Models\ChartAccount;
use App\Models\CommissionEntry;
use App\Models\FinancialAccount;
use App\Models\LedgerEntry;
use App\Models\Receivable;
use App\Models\StockMovement;
use App\Models\Tab;
use App\Models\TabItem;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Painel do dono, DRE gerencial por competência e fluxo de caixa por liquidação (1.25).
 * Tudo sai do registro financeiro (ADR-0010): nada é recalculado à parte, nada é inventado.
 * Relatório gerencial: não substitui a escrituração contábil.
 */
final class ManagementReport
{
    public const DISCLAIMER = 'Relatório gerencial. Não substitui a escrituração contábil.';

    /** Linhas do DRE: [chave, rótulo, grupos do plano (dre_group) ou fórmula, sinal de exibição]. */
    private const DRE = [
        ['services', 'Receita de serviços', ['services_revenue']],
        ['products', 'Receita de produtos', ['products_revenue']],
        ['other_revenue', 'Outras receitas (aluguel de cadeira, avulsas)', ['other_revenue']],
        ['gross', 'MOVIMENTO BRUTO', '=services+products+other_revenue'],
        ['partner_share', 'Cotas-partes de parceiros e valores de locatários', ['partner_share']],
        ['own_revenue', 'RECEITA PRÓPRIA', '=gross+partner_share'],
        ['cogs_products', 'Custo dos produtos vendidos', ['cogs_products']],
        ['cogs_supplies', 'Material usado nos serviços', ['cogs_supplies']],
        ['commissions', 'Comissões, repasses e bonificações', ['commissions']],
        ['contribution', 'MARGEM DE CONTRIBUIÇÃO', '=own_revenue+cogs_products+cogs_supplies+commissions'],
        ['staff', 'Despesas com pessoal', ['staff']],
        ['occupancy', 'Despesas de ocupação', ['occupancy']],
        ['operating', 'Despesas operacionais', ['operating']],
        ['administrative', 'Despesas administrativas (pró-labore, sócios)', ['administrative']],
        ['taxes', 'Impostos e taxas', ['taxes']],
        ['card_fees', 'Taxas de cartão e operadoras', ['card_fees']],
        ['financial', 'Resultado financeiro (juros, descontos, perdas)', ['financial']],
        ['result', 'RESULTADO DO MÊS', '=contribution+staff+occupancy+operating+administrative+taxes+card_fees+financial'],
    ];

    /** @param  list<string>  $unitIds */
    public function __construct(private readonly array $unitIds, private readonly string $month) {}

    public function monthStart(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->month.'-01');
    }

    /** @return array<string, int> valor por grupo do DRE no mês (competência) */
    public function groups(?string $month = null): array
    {
        $start = $month !== null ? CarbonImmutable::parse($month.'-01') : $this->monthStart();

        return LedgerEntry::query()->join('chart_accounts as c', 'c.id', '=', 'ledger_entries.chart_account_id')
            ->whereIn('ledger_entries.unit_id', $this->unitIds)->where('ledger_entries.competence', $start->toDateString())
            ->where('ledger_entries.result_cents', '!=', 0)
            ->groupBy('c.dre_group')->selectRaw('c.dre_group as g, sum(ledger_entries.result_cents) as total')
            ->pluck('total', 'g')->map(fn ($v) => (int) $v)->all();
    }

    /** @return list<array{key: string, label: string, cents: int, label_value: string, total: bool, percent: string|null}> */
    public function dre(?string $month = null): array
    {
        $groups = $this->groups($month);
        $values = array_fill_keys(array_column(self::DRE, 0), 0);
        foreach (self::DRE as [$key, $_, $def]) {
            $values[$key] = is_array($def)
                ? array_sum(array_map(fn ($g) => $groups[$g] ?? 0, $def))
                : array_sum(array_map(fn ($k) => $values[$k], explode('+', substr($def, 1))));
        }
        $base = $values['gross'];

        return array_values(array_map(fn ($line) => [
            'key' => $line[0], 'label' => $line[1], 'cents' => $values[$line[0]], 'label_value' => Money::format($values[$line[0]]),
            'total' => is_string($line[2]), 'percent' => $base > 0 ? number_format($values[$line[0]] * 100 / $base, 1, ',', '.').'%' : null,
        ], self::DRE));
    }

    /**
     * Fora do resultado: consumo da equipe, compras de estoque, vales, aportes, empréstimos, distribuição.
     *
     * @return list<array{label: string, cents: int, value: string}>
     */
    public function outsideResult(): array
    {
        $start = $this->monthStart();
        $end = $start->endOfMonth()->toDateString();
        $consumption = (int) LedgerEntry::query()->whereIn('unit_id', $this->unitIds)->where('competence', $start->toDateString())->where('nature', 'staff_consumption')->sum('result_cents');
        $cash = LedgerEntry::query()->whereIn('unit_id', $this->unitIds)->whereBetween('settled_on', [$start->toDateString(), $end])
            ->whereIn('nature', ['advance', 'capital_contribution', 'loan_in', 'loan_repayment', 'profit_distribution'])
            ->groupBy('nature')->selectRaw('nature, sum(cash_cents) as total')->pluck('total', 'nature')->map(fn ($v) => (int) $v);
        $stock = (int) -LedgerEntry::query()->join('chart_accounts as c', 'c.id', '=', 'ledger_entries.chart_account_id')
            ->whereIn('ledger_entries.unit_id', $this->unitIds)->where('c.key', 'nonresult.stock_purchase')
            ->whereBetween('ledger_entries.settled_on', [$start->toDateString(), $end])->sum('ledger_entries.cash_cents');
        $rows = [
            ['label' => 'Consumo da equipe (recuperado no salário/acerto)', 'cents' => $consumption],
            ['label' => 'Compras de estoque pagas', 'cents' => $stock],
            ['label' => 'Vales pagos', 'cents' => -(int) ($cash['advance'] ?? 0)],
            ['label' => 'Aportes dos sócios', 'cents' => (int) ($cash['capital_contribution'] ?? 0)],
            ['label' => 'Empréstimos recebidos', 'cents' => (int) ($cash['loan_in'] ?? 0)],
            ['label' => 'Empréstimos pagos', 'cents' => -(int) ($cash['loan_repayment'] ?? 0)],
            ['label' => 'Distribuição de lucros', 'cents' => -(int) ($cash['profit_distribution'] ?? 0)],
        ];

        return array_map(fn ($r) => $r + ['value' => Money::format($r['cents'])], $rows);
    }

    /**
     * F30, F31 e pendências de classificação: o DRE avisa, nunca inventa.
     *
     * @return list<array{code: string, message: string}>
     */
    public function warnings(): array
    {
        $start = $this->monthStart();
        $end = $start->endOfMonth()->toDateString();
        $tabIds = Tab::query()->whereIn('unit_id', $this->unitIds)->where('status', Tab::PAID)->whereBetween('business_date', [$start->toDateString(), $end])->select('id');
        $servicesNoSheet = (int) TabItem::query()->whereIn('tab_id', $tabIds)->where('kind', '!=', TabItem::PRODUCT)->whereNull('material_cost_cents')->sum('quantity');
        $productItems = TabItem::query()->whereIn('tab_id', $tabIds)->where('kind', TabItem::PRODUCT)->pluck('id');
        $productsNoCost = $productItems->isEmpty() ? 0 : StockMovement::query()->whereIn('tab_item_id', $productItems)->where('kind', StockMovement::SALE)->whereNull('unit_cost_cents')->count();
        $openBills = Bill::query()->whereIn('unit_id', $this->unitIds)->where('status', Bill::OPEN)->where('competence', $start->toDateString());
        $pendingContracts = CommissionEntry::query()->whereIn('unit_id', $this->unitIds)->whereBetween('business_date', [$start->toDateString(), $end])
            ->where('status', '!=', CommissionEntry::CANCELLED)
            ->where(fn ($q) => $q->whereNull('contract_kind')->orWhere('contract_kind', 'pending')->orWhere(fn ($p) => $p->where('contract_kind', 'partner')->where('contract_regular', false)))
            ->distinct('professional_id')->count('professional_id');

        // Frases para o dono, sem jargão: o que aconteceu e o efeito nos números.
        $n = fn (int $q, string $one, string $many) => $q === 1 ? $one : str_replace('{n}', (string) $q, $many);

        return array_values(array_filter([
            $servicesNoSheet > 0 ? ['code' => 'services_without_sheet', 'message' => $n($servicesNoSheet,
                '1 serviço foi feito sem a lista de material cadastrada, então o gasto com material dele não entrou na conta.',
                '{n} serviços foram feitos sem a lista de material cadastrada, então o gasto com material deles não entrou na conta.')] : null,
            $productsNoCost > 0 ? ['code' => 'products_without_cost', 'message' => $n($productsNoCost,
                '1 produto vendido não tem o preço de compra cadastrado, então o lucro dele aparece maior do que é.',
                '{n} produtos vendidos não têm o preço de compra cadastrado, então o lucro deles aparece maior do que é.')] : null,
            $openBills->exists() ? ['code' => 'open_bills', 'message' => 'Ainda faltam pagar '.Money::format((int) (clone $openBills)->sum('amount_cents')).' em contas deste mês. Elas já contam no resultado do mês.'] : null,
            $pendingContracts > 0 ? ['code' => 'pending_contracts', 'message' => $n($pendingContracts,
                '1 profissional está sem o tipo de vínculo definido (funcionário, parceiro ou aluguel de cadeira). Por enquanto, o que ele recebe conta como comissão.',
                '{n} profissionais estão sem o tipo de vínculo definido (funcionário, parceiro ou aluguel de cadeira). Por enquanto, o que eles recebem conta como comissão.')] : null,
        ]));
    }

    /**
     * Fluxo de caixa do mês por liquidação: saldo inicial, entradas e saídas por natureza, saldo final e série diária.
     *
     * @return array<string, mixed>
     */
    public function cashFlow(): array
    {
        $start = $this->monthStart();
        $end = $start->endOfMonth()->toDateString();
        $base = fn () => LedgerEntry::query()->whereIn('unit_id', $this->unitIds)->where('cash_cents', '!=', 0);
        $opening = (int) $base()->where('settled_on', '<', $start->toDateString())->sum('cash_cents')
            + (int) FinancialAccount::query()->where(fn ($q) => $q->whereIn('unit_id', $this->unitIds)->orWhereNull('unit_id'))->sum('opening_balance_cents');
        $byNature = $base()->toBase()->whereBetween('settled_on', [$start->toDateString(), $end])->groupBy('nature')
            ->selectRaw('nature, sum(case when cash_cents > 0 then cash_cents else 0 end) as inflow, sum(case when cash_cents < 0 then cash_cents else 0 end) as outflow')->get();
        $labels = collect(LedgerNature::cases())->mapWithKeys(fn ($n) => [$n->value => $n->label()]);
        $rows = $byNature->map(fn ($r) => ['nature' => $r->nature, 'label' => $labels[$r->nature] ?? $r->nature, 'in' => (int) $r->inflow, 'out' => (int) $r->outflow])
            ->sortBy('label')->values();
        $in = (int) $rows->sum('in');
        $out = (int) $rows->sum('out');
        $daily = $base()->toBase()->whereBetween('settled_on', [$start->toDateString(), $end])->groupBy('settled_on')
            ->selectRaw('settled_on, sum(cash_cents) as net')->orderBy('settled_on')->get()
            ->map(fn ($r) => ['date' => CarbonImmutable::parse($r->settled_on)->format('d/m'), 'net_cents' => (int) $r->net]);
        $accounts = $base()->where('settled_on', '<=', $end)->whereNotNull('financial_account_id')->groupBy('financial_account_id')
            ->selectRaw('financial_account_id, sum(cash_cents) as total')->pluck('total', 'financial_account_id');
        $accountRows = FinancialAccount::query()->whereIn('id', $accounts->keys())->get()->map(fn (FinancialAccount $a) => [
            'name' => $a->name, 'cents' => (int) $accounts[$a->id] + $a->opening_balance_cents, 'label' => Money::format((int) $accounts[$a->id] + $a->opening_balance_cents),
        ])->values();
        $unassigned = (int) $base()->where('settled_on', '<=', $end)->whereNull('financial_account_id')->sum('cash_cents');

        return [
            'opening_label' => Money::format($opening), 'in_label' => Money::format($in), 'out_label' => Money::format($out),
            'closing_label' => Money::format($opening + $in + $out), 'closing_cents' => $opening + $in + $out,
            'rows' => $rows->map(fn ($r) => $r + ['in_label' => $r['in'] ? Money::format($r['in']) : null, 'out_label' => $r['out'] ? Money::format($r['out']) : null])->all(),
            'daily' => $daily->all(),
            'accounts' => $accountRows->all(),
            'unassigned_label' => $unassigned !== 0 ? Money::format($unassigned) : null,
        ];
    }

    /**
     * Painel do dono (1.25): faturamento, ticket, resultado, margem, mês anterior, próximos 7 dias e séries.
     *
     * @return array<string, mixed>
     */
    public function panel(string $today): array
    {
        $current = $this->dre();
        $previousMonth = $this->monthStart()->subMonth()->format('Y-m');
        $previous = collect($this->dre($previousMonth))->keyBy('key');
        $get = fn (array $dre, string $k) => (int) (collect($dre)->firstWhere('key', $k)['cents'] ?? 0);
        $start = $this->monthStart();
        $end = $start->endOfMonth()->toDateString();
        $paidTabs = Tab::query()->whereIn('unit_id', $this->unitIds)->where('status', Tab::PAID)->whereBetween('business_date', [$start->toDateString(), $end]);
        $tabsCount = (clone $paidTabs)->count();
        $tabRevenue = $get($current, 'services') + $get($current, 'products');
        $prevTabs = Tab::query()->whereIn('unit_id', $this->unitIds)->where('status', Tab::PAID)
            ->whereBetween('business_date', [$start->subMonth()->toDateString(), $start->subMonth()->endOfMonth()->toDateString()])->count();
        $variation = function (int $now, int $before): ?string {
            if ($before === 0) {
                return null;
            }

            return ($now >= $before ? '+' : '').number_format(($now - $before) * 100 / abs($before), 1, ',', '.').'%';
        };
        $gross = $get($current, 'gross');
        $result = $get($current, 'result');
        $in7 = CarbonImmutable::parse($today)->addDays(7)->toDateString();
        $payable = Bill::query()->whereIn('unit_id', $this->unitIds)->where('status', Bill::OPEN);
        $receivable = Receivable::query()->whereIn('unit_id', $this->unitIds)->where('status', Receivable::PENDING);
        $daily = LedgerEntry::query()->toBase()->join('chart_accounts as c', 'c.id', '=', 'ledger_entries.chart_account_id')
            ->whereIn('ledger_entries.unit_id', $this->unitIds)->where('ledger_entries.competence', $start->toDateString())
            ->whereIn('c.dre_group', ['services_revenue', 'products_revenue', 'other_revenue'])
            ->groupBy('ledger_entries.occurred_on')->selectRaw('ledger_entries.occurred_on as d, sum(ledger_entries.result_cents) as total')->orderBy('d')->get()
            ->map(fn ($r) => ['date' => CarbonImmutable::parse($r->d)->format('d/m'), 'cents' => (int) $r->total, 'label' => Money::format((int) $r->total)]);
        $expenses = LedgerEntry::query()->toBase()->join('chart_accounts as c', 'c.id', '=', 'ledger_entries.chart_account_id')
            ->whereIn('ledger_entries.unit_id', $this->unitIds)->where('ledger_entries.competence', $start->toDateString())->where('ledger_entries.result_cents', '<', 0)
            ->whereIn('c.nature', ['expense', 'cost'])->groupBy('c.name')->selectRaw('c.name as n, sum(ledger_entries.result_cents) as total')->orderBy('total')->get()
            ->map(fn ($r) => ['name' => $r->n, 'cents' => -(int) $r->total, 'label' => Money::format(-(int) $r->total)]);
        $sumLabel = fn ($q) => ['count' => (int) $q->count(), 'label' => Money::format((int) $q->sum($q->getModel() instanceof Bill ? 'amount_cents' : 'net_cents'))];

        return [
            'revenue' => ['label' => Money::format($gross), 'cents' => $gross, 'variation' => $variation($gross, (int) ($previous['gross']['cents'] ?? 0))],
            'tabs' => ['count' => $tabsCount, 'variation' => $variation($tabsCount, $prevTabs)],
            'ticket' => ['label' => $tabsCount > 0 ? Money::format(intdiv($tabRevenue, $tabsCount)) : null],
            'costs' => ['label' => Money::format($gross - $result)],
            'result' => ['label' => Money::format($result), 'cents' => $result, 'variation' => $variation($result, (int) ($previous['result']['cents'] ?? 0))],
            'margin' => ['label' => $gross > 0 ? number_format($result * 100 / $gross, 1, ',', '.').'%' : null],
            'next_7_days' => [
                'payable' => $sumLabel((clone $payable)->whereBetween('due_on', [$today, $in7])),
                'receivable' => $sumLabel((clone $receivable)->whereBetween('expected_on', [$today, $in7])),
                'overdue_payable' => $sumLabel((clone $payable)->where('due_on', '<', $today)),
                'overdue_receivable' => $sumLabel((clone $receivable)->where('expected_on', '<', $today)),
            ],
            'daily_revenue' => $daily->all(),
            'expenses_by_account' => $expenses->all(),
        ];
    }

    /**
     * Indicadores (1.25): rentabilidade por serviço e por profissional, ticket e evolução mensal.
     * Receita do item = valor final dele na comanda (descontos rateados, F-totais); custo = material e
     * comissão gravados. Itens sem custo entram com zero e são contados.
     *
     * @return array<string, mixed>
     */
    public function indicators(): array
    {
        $start = $this->monthStart();
        $tabs = Tab::query()->with('items.professional')->whereIn('unit_id', $this->unitIds)->where('status', Tab::PAID)
            ->whereBetween('business_date', [$start->toDateString(), $start->endOfMonth()->toDateString()])->get();
        $itemIds = $tabs->flatMap(fn (Tab $t) => $t->items->pluck('id'))->all();
        $commission = $itemIds === [] ? collect() : CommissionEntry::query()->whereIn('tab_item_id', $itemIds)->where('status', '!=', CommissionEntry::CANCELLED)
            ->groupBy('tab_item_id')->selectRaw('tab_item_id, sum(amount_cents) as total')->pluck('total', 'tab_item_id');
        $byService = $byPro = [];
        foreach ($tabs as $tab) {
            $final = TabTotals::of($tab)->finalByItem;
            foreach ($tab->items as $item) {
                $revenue = $final[$item->id] ?? 0;
                $paid = (int) ($commission[$item->id] ?? 0);
                $material = $item->isProduct() ? 0 : (int) $item->material_cost_cents * $item->quantity;
                if (! $item->isProduct()) {
                    $k = $item->name;
                    $byService[$k] ??= ['name' => $k, 'quantity' => 0, 'revenue' => 0, 'cost' => 0];
                    $byService[$k]['quantity'] += $item->quantity;
                    $byService[$k]['revenue'] += $revenue;
                    $byService[$k]['cost'] += $material + $paid;
                }
                if ($item->professional_id !== null) {
                    $p = $item->professional_id;
                    $byPro[$p] ??= ['name' => $item->professional !== null ? $item->professional->display_name : '—', 'quantity' => 0, 'revenue' => 0, 'cost' => 0, 'tabs' => []];
                    $byPro[$p]['quantity'] += $item->quantity;
                    $byPro[$p]['revenue'] += $revenue;
                    $byPro[$p]['cost'] += $material + $paid;
                    $byPro[$p]['tabs'][$tab->id] = true;
                }
            }
        }
        $present = fn (array $r) => [
            'name' => $r['name'], 'quantity' => $r['quantity'], 'revenue_label' => Money::format($r['revenue']), 'cost_label' => Money::format($r['cost']),
            'contribution_label' => Money::format($r['revenue'] - $r['cost']), 'contribution_cents' => $r['revenue'] - $r['cost'],
            'margin' => $r['revenue'] > 0 ? number_format(($r['revenue'] - $r['cost']) * 100 / $r['revenue'], 1, ',', '.').'%' : null,
        ] + (isset($r['tabs']) ? ['ticket_label' => count($r['tabs']) > 0 ? Money::format(intdiv($r['revenue'], count($r['tabs']))) : null] : []);
        $evolution = [];
        for ($i = 11; $i >= 0; $i--) {
            $m = $start->subMonthsNoOverflow($i)->format('Y-m');
            $dre = collect($this->dre($m))->keyBy('key');
            $evolution[] = ['month' => CarbonImmutable::parse($m.'-01')->format('m/Y'), 'gross_cents' => $dre['gross']['cents'], 'result_cents' => $dre['result']['cents'],
                'gross_label' => $dre['gross']['label_value'], 'result_label' => $dre['result']['label_value']];
        }

        return [
            'services' => collect($byService)->sortByDesc('revenue')->map($present)->values()->all(),
            'professionals' => collect($byPro)->sortByDesc('revenue')->map($present)->values()->all(),
            'evolution' => $evolution,
        ];
    }

    /**
     * Lançamentos do mês para a planilha do contador (F32): pagos e recebidos (liquidação) e competência.
     *
     * @return Collection<int, LedgerEntry>
     */
    public function entries(): Collection
    {
        $start = $this->monthStart();
        $end = $start->endOfMonth()->toDateString();

        return LedgerEntry::query()->with(['chartAccount', 'unit', 'counterparty', 'financialAccount'])->whereIn('unit_id', $this->unitIds)
            ->where(fn ($q) => $q->where('competence', $start->toDateString())->orWhereBetween('settled_on', [$start->toDateString(), $end]))
            ->orderBy('occurred_on')->orderBy('created_at')->get();
    }

    public static function chartName(string $id): string
    {
        return (string) ChartAccount::query()->whereKey($id)->value('name');
    }
}
