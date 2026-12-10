<?php

namespace App\Actions\Finance;

use App\Audit\AuditLogger;
use App\Domain\Ledger\FinancialRecorder;
use App\Domain\Ledger\LedgerNature;
use App\Exceptions\BusinessRuleException;
use App\Models\ChartAccount;
use App\Models\FinancialAccount;
use App\Models\LedgerEntry;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lançamentos manuais do registro financeiro (1.24b): aporte, empréstimo, pró-labore, distribuição
 * de lucros, outras receitas/despesas, ajustes e transferência entre contas da própria barbearia.
 * São REGISTROS de fatos externos: nada aqui movimenta dinheiro (ADR-0006).
 */
final class ManageLedger
{
    public const MAX_DAYS_BACK = 366;

    public function __construct(private readonly FinancialRecorder $recorder, private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data  nature, amount_cents, occurred_on, description; opcionais competence, settled_on,
     *                                      direction (in|out), effect (cash|result), financial_account_id, counterparty_id, cost_center_id, chart_account_id
     * @return list<LedgerEntry>
     */
    public function manual(Unit $unit, array $data, User $actor): array
    {
        $str = fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $nature = LedgerNature::tryFrom((string) $str('nature'));
        if ($nature === null || ! $nature->isManual()) {
            throw new BusinessRuleException('invalid_financial_nature', 'Esta natureza nasce das operações e não pode ser lançada à mão.', 422, ['nature' => ['Natureza inválida.']]);
        }
        $occurred = (string) $str('occurred_on');
        $this->assertDate($unit, $occurred, 'occurred_on');
        $amount = (int) $data['amount_cents'];
        $settled = $str('settled_on');
        if ($settled !== null) {
            $this->assertDate($unit, $settled, 'settled_on');
        }
        $competence = $str('competence') ?? $occurred;
        $out = $str('direction') === 'out';
        $chart = $this->chartFor($nature, $str('chart_account_id'));
        $account = $str('financial_account_id');
        $group = (string) Str::uuid7();
        $description = trim((string) preg_replace('/\s+/u', ' ', (string) $str('description')));
        $base = [
            'occurred_on' => $occurred, 'origin_type' => 'manual', 'origin_id' => null, 'group_id' => $group, 'description' => $description,
            'counterparty_id' => $str('counterparty_id'), 'cost_center_id' => $str('cost_center_id'), 'created_by' => $actor->id,
        ];
        $effects = $nature->effects();
        $onCash = ($str('effect') ?? 'cash') === 'cash';

        return DB::transaction(function () use ($unit, $nature, $amount, $settled, $chart, $group, $base, $effects, $account, $competence, $out, $onCash, $occurred, $description) {
            $entries = [];
            if ($effects['result'] !== '0' && $effects['cash'] === '0') {
                // receita/despesa por competência; liquidação só se informada (entrada/saída separada)
                $sign = $effects['result'] === '±' ? ($out ? -1 : 1) : ($effects['result'] === '+' ? 1 : -1);
                $entries[] = $this->recorder->post($unit, "manual:{$group}:result", $nature, $base + [
                    'result_cents' => $sign * $amount, 'competence' => $competence, 'chart_account_id' => $chart,
                ]);
                if ($settled !== null) {
                    $entries[] = $this->recorder->post($unit, "manual:{$group}:cash", $sign > 0 ? LedgerNature::ReceivableReceipt : LedgerNature::BillPayment, [
                        'cash_cents' => $sign * $amount, 'occurred_on' => $settled, 'settled_on' => $settled, 'financial_account_id' => $account,
                        'description' => ($sign > 0 ? 'Recebimento · ' : 'Pagamento · ').$description,
                    ] + $base);
                }
            } elseif ($nature === LedgerNature::Adjustment) {
                $sign = $out ? -1 : 1;
                $entries[] = $this->recorder->post($unit, "manual:{$group}:adjustment", $nature, ($onCash
                    ? ['cash_cents' => $sign * $amount, 'settled_on' => $settled ?? $occurred, 'financial_account_id' => $account]
                    : ['result_cents' => $sign * $amount, 'competence' => $competence]) + ['chart_account_id' => $chart] + $base);
            } else {
                // aporte, empréstimo, distribuição, pró-labore: o fato e a liquidação no mesmo dia
                $cashSign = $effects['cash'] === '+' ? 1 : -1;
                $entries[] = $this->recorder->post($unit, "manual:{$group}:main", $nature, $base + [
                    'cash_cents' => $cashSign * $amount, 'settled_on' => $settled ?? $occurred, 'financial_account_id' => $account,
                    'result_cents' => $effects['result'] === '-' ? -$amount : 0, 'competence' => $effects['result'] === '-' ? $competence : null,
                    'chart_account_id' => $chart,
                ]);
            }
            $entries = array_values(array_filter($entries));
            $this->audit->record('ledger.manual', $entries[0] ?? null, null, [
                'nature' => $nature->label(), 'amount' => Money::format($amount), 'description' => $description,
                'date' => CarbonImmutable::parse($occurred)->format('d/m/Y'),
            ], $unit->id);

            return $entries;
        });
    }

    /**
     * Transferência entre duas contas da própria barbearia: sai de uma, entra na outra; sem resultado.
     *
     * @return list<LedgerEntry>
     */
    public function transfer(Unit $unit, FinancialAccount $from, FinancialAccount $to, int $amount, string $date, string $description, User $actor): array
    {
        if ($from->id === $to->id) {
            throw new BusinessRuleException('same_account', 'Escolha contas diferentes.', 422, ['to_account_id' => ['Conta igual à de origem.']]);
        }
        $this->assertDate($unit, $date, 'occurred_on');
        $group = (string) Str::uuid7();
        $base = ['occurred_on' => $date, 'settled_on' => $date, 'origin_type' => 'transfer', 'group_id' => $group, 'created_by' => $actor->id];

        return DB::transaction(function () use ($unit, $from, $to, $amount, $description, $group, $base, $date) {
            $out = $this->recorder->post($unit, "transfer:{$group}:out", LedgerNature::TransferOut, $base + [
                'cash_cents' => -$amount, 'financial_account_id' => $from->id, 'description' => "Para {$to->name} · {$description}",
            ]);
            $in = $this->recorder->post($unit, "transfer:{$group}:in", LedgerNature::TransferIn, $base + [
                'cash_cents' => $amount, 'financial_account_id' => $to->id, 'description' => "De {$from->name} · {$description}",
            ]);
            $this->audit->record('ledger.transfer', $out, null, [
                'from' => $from->name, 'to' => $to->name, 'amount' => Money::format($amount), 'date' => CarbonImmutable::parse($date)->format('d/m/Y'),
            ], $unit->id);

            return array_values(array_filter([$out, $in]));
        });
    }

    /**
     * Só lançamentos manuais e transferências são estornados aqui; os demais, pela própria operação.
     *
     * @return list<LedgerEntry>
     */
    public function reverse(LedgerEntry $entry, string $reason): array
    {
        if (! in_array($entry->origin_type, ['manual', 'transfer'], true)) {
            throw new BusinessRuleException('entry_not_manual', 'Este lançamento nasceu de uma operação (comanda, conta, acerto). Corrija pela operação.', 409);
        }
        if ($entry->reversal_of !== null) {
            throw new BusinessRuleException('entry_is_reversal', 'Este lançamento já é um estorno.', 409);
        }

        return DB::transaction(function () use ($entry, $reason) {
            $group = LedgerEntry::query()->where('group_id', $entry->group_id)->whereNull('reversal_of')->lockForUpdate()->get();
            if (LedgerEntry::query()->whereIn('reversal_of', $group->modelKeys())->exists()) {
                throw new BusinessRuleException('entry_already_reversed', 'Este lançamento já foi estornado.', 409);
            }
            $out = [];
            foreach ($group as $original) {
                $out[] = $this->recorder->reverse($original, $original->event_key.':reversal', 'Estorno · '.$original->description.' · '.$reason);
            }
            $this->audit->record('ledger.reversed', $entry, null, ['description' => $entry->description, 'reason' => $reason], $entry->unit_id);

            return array_values(array_filter($out));
        });
    }

    private function chartFor(LedgerNature $nature, ?string $chartId): ?string
    {
        if ($chartId === null) {
            return null;
        }
        $chart = ChartAccount::query()->whereKey($chartId)->where('active', true)->first();
        $root = $chart?->parent_id !== null ? ChartAccount::query()->find($chart->parent_id) : $chart;
        if ($chart === null || $root === null || $root->key !== $nature->chartKey() && $chart->key !== $nature->chartKey()) {
            throw new BusinessRuleException('invalid_chart_account', 'A conta do plano escolhida não corresponde a esta natureza.', 422, ['chart_account_id' => ['Conta incompatível.']]);
        }

        return $chart->id;
    }

    private function assertDate(Unit $unit, string $date, string $field): void
    {
        $today = CarbonImmutable::now()->setTimezone($unit->timezone)->toDateString();
        if ($date > $today || $date < CarbonImmutable::parse($today)->subDays(self::MAX_DAYS_BACK)->toDateString()) {
            throw new BusinessRuleException('invalid_date', 'A data precisa ser de hoje até um ano atrás.', 422, [$field => ['Data fora do permitido.']]);
        }
    }
}
