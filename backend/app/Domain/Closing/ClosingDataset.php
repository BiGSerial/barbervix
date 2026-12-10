<?php

namespace App\Domain\Closing;

use App\Domain\Ledger\LedgerNature;
use App\Domain\Reports\ManagementReport;
use App\Models\Bill;
use App\Models\CommissionPayout;
use App\Models\Counterparty;
use App\Models\Document;
use App\Models\Receivable;
use App\Models\StatementLine;
use App\Models\StockMovement;
use App\Support\Export\Csv;
use Carbon\CarbonImmutable;

/**
 * Captura, no ato de encerrar, tudo o que o pacote do contador mostra (auditoria do 1.31):
 * escopo (empresa, CNPJ e unidades daquele momento), DRE, caixa, planilhas já formatadas, a lista
 * de comprovantes com SHA-256 e as contrapartes referenciadas. Depois disso o pacote não consulta
 * dados atuais: liquidações, cadastros ou unidades que mudarem não alteram a versão encerrada.
 *
 * Linhas que citam contraparte levam, na última posição, o id dela (chave `CP`); o pacote troca
 * pelo documento formatado só com autorização expressa, ou remove a coluna.
 */
final class ClosingDataset
{
    public const CP = '@cp:';

    /** @return array<string, mixed> */
    public static function capture(ClosingScope $scope): array
    {
        $units = $scope->unitIds();
        $month = $scope->month->format('Y-m');
        $from = $scope->month->toDateString();
        $to = $scope->month->endOfMonth()->toDateString();
        $report = new ManagementReport($units, $month);
        $tz = $scope->units->first()->timezone ?? 'America/Sao_Paulo';
        $m = fn (int $c) => Csv::money($c);
        $d = fn ($date) => $date !== null ? CarbonImmutable::parse($date)->format('d/m/Y') : '';
        $cp = fn (?string $id) => self::CP.($id ?? '');
        $counterparties = [];

        $dre = array_map(fn ($l) => ['key' => $l['key'], 'label' => $l['label'], 'cents' => (int) $l['cents'], 'percent' => (string) $l['percent'],
            'total' => $l['total'], 'label_value' => (string) $l['label_value']], $report->dre());
        $outside = array_map(fn ($o) => ['label' => $o['label'], 'cents' => (int) $o['cents'], 'value' => (string) $o['value']], $report->outsideResult());
        $flow = $report->cashFlow();

        $sheets = [];
        $sheets['DRE'] = [['Conta', 'Valor (R$)', '% do movimento bruto'], ...array_map(fn ($l) => [$l['label'], $m($l['cents']), $l['percent']], $dre),
            [], ['Fora do resultado', '', ''], ...array_map(fn ($o) => [$o['label'], $m($o['cents']), ''], $outside)];
        $sheets['Lançamentos'] = [['Data', 'Competência', 'Liquidação', 'Unidade', 'Natureza', 'Conta', 'Descrição', 'Contraparte', 'Conta financeira', 'Resultado (R$)', 'Caixa (R$)', 'Estorno', 'Chave', $cp('header')]];
        foreach ($report->entries() as $e) {
            $counterparties[] = $e->counterparty_id;
            $sheets['Lançamentos'][] = [$d($e->occurred_on), $e->competence?->format('m/Y') ?? '', $d($e->settled_on), $e->unit->name, LedgerNature::from($e->nature)->label(),
                $e->chartAccount->code.' '.$e->chartAccount->name, $e->description, $e->counterparty->name ?? '', $e->financialAccount->name ?? '',
                $m($e->result_cents), $m($e->cash_cents), $e->reversal_of !== null ? 'sim' : '', $e->event_key, $cp($e->counterparty_id)];
        }
        $sheets['Caixa'] = [['Natureza', 'Entradas (R$)', 'Saídas (R$)'], ...array_map(fn ($r) => [$r['label'], $m($r['in']), $m($r['out'])], $flow['rows']),
            [], ['Saldo inicial', $flow['opening_label'], ''], ['Saldo final', $flow['closing_label'], '']];
        $sheets['Contas a pagar'] = [['Unidade', 'Descrição', 'Categoria', 'Competência', 'Vencimento', 'Valor (R$)', 'Situação', 'Pago em', 'Valor pago (R$)', 'Forma', 'Credor', $cp('header')]];
        foreach (Bill::query()->with(['unit', 'counterparty'])->whereIn('unit_id', $units)->where(fn ($q) => $q->whereDate('competence', $from)->orWhereBetween('paid_on', [$from, $to]))->orderBy('due_on')->orderBy('id')->get() as $b) {
            $counterparties[] = $b->counterparty_id;
            $sheets['Contas a pagar'][] = [$b->unit->name, $b->description, $b->category, $b->competence->format('m/Y'), $d($b->due_on), $m($b->amount_cents), $b->status,
                $d($b->paid_on), $b->paid_cents !== null ? $m($b->paid_cents) : '', (string) $b->paid_method, $b->counterparty->name ?? '', $cp($b->counterparty_id)];
        }
        $sheets['Contas a receber'] = [['Unidade', 'Origem', 'Descrição', 'Competência', 'Previsto', 'Bruto (R$)', 'Taxa (R$)', 'Líquido (R$)', 'Situação', 'Recebido em', 'Devedor', $cp('header')]];
        foreach (Receivable::query()->with(['unit', 'counterparty'])->whereIn('unit_id', $units)->where(fn ($q) => $q->whereDate('competence', $from)->orWhereBetween('received_on', [$from, $to]))->orderBy('expected_on')->orderBy('id')->get() as $r) {
            $counterparties[] = $r->counterparty_id;
            $sheets['Contas a receber'][] = [$r->unit->name, $r->source, $r->description, $r->competence->format('m/Y'), $d($r->expected_on), $m($r->gross_cents), $m($r->fee_cents), $m($r->net_cents),
                $r->status, $d($r->received_on), $r->counterparty->name ?? '', $cp($r->counterparty_id)];
        }
        $sheets['Acertos'] = [['Unidade', 'Recibo', 'Profissional', 'Período', 'Comissão (R$)', 'Bônus (R$)', 'Vales (R$)', 'Consumo (R$)', 'Líquido (R$)', 'Pago em', 'Forma', 'Situação']];
        foreach (CommissionPayout::query()->with(['unit', 'professional'])->whereIn('unit_id', $units)->whereBetween('paid_on', [$from, $to])->orderBy('paid_on')->orderBy('id')->get() as $p) {
            $sheets['Acertos'][] = [$p->unit->name, $p->code(), $p->professional->display_name, $d($p->period_from).' a '.$d($p->period_to), $m($p->commission_cents), $m($p->bonus_cents),
                $m($p->advance_cents), $m($p->consumption_cents), $m($p->net_cents), $d($p->paid_on), $p->method, $p->status];
        }
        $sheets['Estoque'] = [['Data', 'Unidade', 'Produto', 'Movimento', 'Quantidade', 'Saldo depois', 'Custo unitário (R$)', 'Motivo']];
        $fromUtc = $scope->month->setTimezone($tz)->startOfMonth()->utc();
        foreach (StockMovement::query()->with(['unit', 'product'])->whereIn('unit_id', $units)->whereBetween('created_at', [$fromUtc, $fromUtc->setTimezone($tz)->endOfMonth()->utc()])->orderBy('created_at')->orderBy('id')->get() as $s) {
            $sheets['Estoque'][] = [$s->created_at->setTimezone($tz)->format('d/m/Y H:i'), $s->unit->name ?? '', $s->product->name ?? '', $s->kind, (string) $s->quantity, (string) $s->balance_after,
                $s->unit_cost_cents !== null ? $m($s->unit_cost_cents) : '', (string) $s->reason];
        }
        $sheets['Conciliação'] = [['Data', 'Conta', 'Descrição', 'Valor (R$)', 'Situação', 'Motivo (ignorada)', 'Documento do banco']];
        foreach (StatementLine::query()->join('financial_accounts as fa', 'fa.id', '=', 'statement_lines.financial_account_id')->whereIn('fa.unit_id', $units)
            ->where('statement_lines.status', '!=', StatementLine::STAGED)->whereBetween('statement_lines.posted_on', [$from, $to])->orderBy('statement_lines.posted_on')->orderBy('statement_lines.id')
            ->get(['statement_lines.*', 'fa.name as account_name']) as $l) {
            $sheets['Conciliação'][] = [$d($l->posted_on), (string) $l->getAttribute('account_name'), $l->description, $m($l->amount_cents), $l->status, (string) $l->ignore_reason, (string) $l->reference];
        }

        $documents = Document::query()->where(fn ($q) => $q->whereIn('unit_id', $units)->orWhereNull('unit_id'))->whereDate('competence', $from)
            ->whereNull('discarded_at')->whereNull('purged_at')->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (Document $doc) => ['id' => $doc->id, 'kind' => $doc->kind, 'kind_label' => Document::KINDS[$doc->kind], 'title' => $doc->title, 'extension' => $doc->extension,
                'attachable_type' => (string) $doc->attachable_type, 'sha256' => $doc->sha256, 'size_bytes' => (int) $doc->size_bytes])->values()->all();

        $ids = array_values(array_unique(array_filter($counterparties)));
        $parties = [];
        foreach (Counterparty::query()->whereIn('id', $ids)->orderBy('id')->get() as $c) {
            $parties[$c->id] = ['name' => $c->name, 'kind' => $c->kind, 'tax_id_type' => $c->tax_id_type, 'tax_id' => $c->formattedTaxId()];
        }

        return [
            'schema' => 'barbervix.closing_dataset.v1',
            'scope' => [
                'fiscal_entity' => $scope->entity !== null ? ['id' => $scope->entity->id, 'name' => $scope->entity->label(), 'cnpj' => $scope->entity->formattedCnpj()] : null,
                'label' => $scope->label(),
                'competence' => $month,
                'timezone' => $tz,
                'units' => $scope->units->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values()->all(),
            ],
            'dre' => $dre,
            'outside_result' => $outside,
            'warnings' => array_map(fn ($w) => ['code' => (string) $w['code'], 'message' => (string) $w['message']], $report->warnings()),
            'sheets' => $sheets,
            'documents' => $documents,
            'counterparties' => $parties,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string> unidades congeladas no encerramento
     */
    public static function unitIds(array $data): array
    {
        return array_values(array_map(fn ($u) => (string) $u['id'], $data['scope']['units'] ?? []));
    }
}
