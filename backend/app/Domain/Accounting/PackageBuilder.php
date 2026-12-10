<?php

namespace App\Domain\Accounting;

use App\Domain\Closing\ClosingScope;
use App\Domain\Ledger\LedgerNature;
use App\Domain\Reports\DrePdf;
use App\Domain\Reports\ManagementReport;
use App\Models\AccountingExport;
use App\Models\Bill;
use App\Models\CommissionPayout;
use App\Models\Document;
use App\Models\Organization;
use App\Models\PeriodClosingVersion;
use App\Models\Receivable;
use App\Models\StatementLine;
use App\Models\StockMovement;
use App\Support\Export\Csv;
use App\Support\Export\Xlsx;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Monta o pacote do contador (1.31) a partir de um mês encerrado: resumo, DRE (PDF/CSV), planilhas
 * CSV individuais e XLSX com abas, comprovantes e extratos do mês, fotografia da versão e manifesto
 * com o SHA-256 de cada arquivo. Só o necessário: sem dump integral, sem credenciais, CPF/CNPJ de
 * terceiros fora (só nomes).
 */
final class PackageBuilder
{
    /** Teto para comprovantes dentro do ZIP; o que passar fica listado como omitido. */
    public const MAX_DOCUMENT_BYTES = 200 * 1024 * 1024;

    /** @return array{path: string, size: int, sha256: string, manifest: array<string, mixed>} */
    public static function build(Organization $org, ClosingScope $scope, PeriodClosingVersion $version, string $exportId): array
    {
        $units = $scope->unitIds();
        $month = $scope->month->format('Y-m');
        $from = $scope->month->toDateString();
        $to = $scope->month->endOfMonth()->toDateString();
        $report = new ManagementReport($units, $month);
        $tz = $scope->units->first()->timezone ?? 'America/Sao_Paulo';
        $m = fn (int $c) => Csv::money($c);
        $d = fn ($date) => $date !== null ? CarbonImmutable::parse($date)->format('d/m/Y') : '';

        $sheets = [];
        $sheets['DRE'] = [['Conta', 'Valor (R$)', '% do movimento bruto'], ...array_map(fn ($l) => [$l['label'], $m($l['cents']), (string) $l['percent']], $report->dre()),
            [], ['Fora do resultado', '', ''], ...array_map(fn ($o) => [$o['label'], $m($o['cents']), ''], $report->outsideResult())];
        $sheets['Lançamentos'] = [['Data', 'Competência', 'Liquidação', 'Unidade', 'Natureza', 'Conta', 'Descrição', 'Contraparte', 'Conta financeira', 'Resultado (R$)', 'Caixa (R$)', 'Estorno', 'Chave']];
        foreach ($report->entries() as $e) {
            $sheets['Lançamentos'][] = [$d($e->occurred_on), $e->competence?->format('m/Y') ?? '', $d($e->settled_on), $e->unit->name, LedgerNature::from($e->nature)->label(),
                $e->chartAccount->code.' '.$e->chartAccount->name, $e->description, $e->counterparty->name ?? '', $e->financialAccount->name ?? '',
                $m($e->result_cents), $m($e->cash_cents), $e->reversal_of !== null ? 'sim' : '', $e->event_key];
        }
        $flow = $report->cashFlow();
        $sheets['Caixa'] = [['Natureza', 'Entradas (R$)', 'Saídas (R$)'], ...array_map(fn ($r) => [$r['label'], $m($r['in']), $m($r['out'])], $flow['rows']),
            [], ['Saldo inicial', $flow['opening_label'], ''], ['Saldo final', $flow['closing_label'], '']];
        $sheets['Contas a pagar'] = [['Unidade', 'Descrição', 'Categoria', 'Competência', 'Vencimento', 'Valor (R$)', 'Situação', 'Pago em', 'Valor pago (R$)', 'Forma']];
        foreach (Bill::query()->with('unit')->whereIn('unit_id', $units)->where(fn ($q) => $q->whereDate('competence', $from)->orWhereBetween('paid_on', [$from, $to]))->orderBy('due_on')->get() as $b) {
            $sheets['Contas a pagar'][] = [$b->unit->name, $b->description, $b->category, $b->competence->format('m/Y'), $d($b->due_on), $m($b->amount_cents), $b->status,
                $d($b->paid_on), $b->paid_cents !== null ? $m($b->paid_cents) : '', (string) $b->paid_method];
        }
        $sheets['Contas a receber'] = [['Unidade', 'Origem', 'Descrição', 'Competência', 'Previsto', 'Bruto (R$)', 'Taxa (R$)', 'Líquido (R$)', 'Situação', 'Recebido em']];
        foreach (Receivable::query()->with('unit')->whereIn('unit_id', $units)->where(fn ($q) => $q->whereDate('competence', $from)->orWhereBetween('received_on', [$from, $to]))->orderBy('expected_on')->get() as $r) {
            $sheets['Contas a receber'][] = [$r->unit->name, $r->source, $r->description, $r->competence->format('m/Y'), $d($r->expected_on), $m($r->gross_cents), $m($r->fee_cents), $m($r->net_cents), $r->status, $d($r->received_on)];
        }
        $sheets['Acertos'] = [['Unidade', 'Recibo', 'Profissional', 'Período', 'Comissão (R$)', 'Bônus (R$)', 'Vales (R$)', 'Consumo (R$)', 'Líquido (R$)', 'Pago em', 'Forma', 'Situação']];
        foreach (CommissionPayout::query()->with(['unit', 'professional'])->whereIn('unit_id', $units)->whereBetween('paid_on', [$from, $to])->orderBy('paid_on')->get() as $p) {
            $sheets['Acertos'][] = [$p->unit->name, $p->code(), $p->professional->display_name, $d($p->period_from).' a '.$d($p->period_to), $m($p->commission_cents), $m($p->bonus_cents),
                $m($p->advance_cents), $m($p->consumption_cents), $m($p->net_cents), $d($p->paid_on), $p->method, $p->status];
        }
        $sheets['Estoque'] = [['Data', 'Unidade', 'Produto', 'Movimento', 'Quantidade', 'Saldo depois', 'Custo unitário (R$)', 'Motivo']];
        $fromUtc = $scope->month->setTimezone($tz)->startOfMonth()->utc();
        foreach (StockMovement::query()->with(['unit', 'product'])->whereIn('unit_id', $units)->whereBetween('created_at', [$fromUtc, $fromUtc->setTimezone($tz)->endOfMonth()->utc()])->orderBy('created_at')->get() as $s) {
            $sheets['Estoque'][] = [$s->created_at->setTimezone($tz)->format('d/m/Y H:i'), $s->unit->name ?? '', $s->product->name ?? '', $s->kind, (string) $s->quantity, (string) $s->balance_after,
                $s->unit_cost_cents !== null ? $m($s->unit_cost_cents) : '', (string) $s->reason];
        }
        $sheets['Conciliação'] = [['Data', 'Conta', 'Descrição', 'Valor (R$)', 'Situação', 'Motivo (ignorada)', 'Documento do banco']];
        foreach (StatementLine::query()->join('financial_accounts as fa', 'fa.id', '=', 'statement_lines.financial_account_id')->whereIn('fa.unit_id', $units)
            ->where('statement_lines.status', '!=', StatementLine::STAGED)->whereBetween('statement_lines.posted_on', [$from, $to])->orderBy('statement_lines.posted_on')
            ->get(['statement_lines.*', 'fa.name as account_name']) as $l) {
            $sheets['Conciliação'][] = [$d($l->posted_on), (string) $l->getAttribute('account_name'), $l->description, $m($l->amount_cents), $l->status, (string) $l->ignore_reason, (string) $l->reference];
        }

        // comprovantes e extratos do mês (privados), dentro do teto
        $docs = Document::query()->where(fn ($q) => $q->whereIn('unit_id', $units)->orWhereNull('unit_id'))->whereDate('competence', $from)
            ->whereNull('discarded_at')->whereNull('purged_at')->orderBy('created_at')->get();
        $sheets['Documentos'] = [['Arquivo no pacote', 'Tipo', 'Título', 'Vínculo', 'SHA-256', 'Tamanho (bytes)']];
        $included = [];
        $omitted = [];
        $budget = self::MAX_DOCUMENT_BYTES;
        foreach ($docs as $i => $doc) {
            $name = sprintf('comprovantes/%03d-%s-%s.%s', $i + 1, $doc->kind, mb_substr(preg_replace('/[^\p{L}\p{N}._-]+/u', '-', $doc->title) ?? 'documento', 0, 60), $doc->extension);
            $fits = $doc->size_bytes <= $budget && Storage::disk(Document::DISK)->exists($doc->path);
            if ($fits) {
                $budget -= $doc->size_bytes;
                $included[$name] = $doc;
            } else {
                $omitted[] = ['title' => $doc->title, 'sha256' => $doc->sha256, 'reason' => 'tamanho total excedido ou arquivo indisponível'];
            }
            $sheets['Documentos'][] = [$fits ? $name : '(omitido)', Document::KINDS[$doc->kind], $doc->title, (string) $doc->attachable_type, $doc->sha256, (string) $doc->size_bytes];
        }

        $disk = Storage::disk(AccountingExport::DISK);
        $disk->makeDirectory('exports/'.$org->id);
        $tmp = tempnam(sys_get_temp_dir(), 'bvx');
        $files = [];
        $files['dre.pdf'] = DrePdf::render($report, $org->publicName(), $scope->units->pluck('name')->implode(', '), $tz);
        $slug = fn (string $n) => (string) preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $n) ?: $n));
        foreach ($sheets as $name => $rows) {
            $files['planilhas/'.trim($slug($name), '-').'.csv'] = Csv::make(array_merge($rows, [[], [ManagementReport::DISCLAIMER]]));
        }
        Xlsx::write((string) $tmp, $sheets);
        $files['planilhas/pacote-'.$month.'.xlsx'] = (string) file_get_contents((string) $tmp);
        @unlink((string) $tmp);
        $files['encerramento-v'.$version->version.'.json'] = (string) json_encode(['sha256' => $version->sha256, 'snapshot' => $version->snapshot], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $files['LEIA-ME.txt'] = implode("\r\n", [
            'Pacote do contador — BarberVix',
            'Empresa: '.$scope->label().($scope->entity !== null ? ' — CNPJ '.$scope->entity->formattedCnpj() : ''),
            'Competência: '.$scope->month->format('m/Y').' — versão do encerramento: '.$version->version.' (SHA-256 '.$version->sha256.')',
            'Unidades: '.$scope->units->pluck('name')->implode(', '),
            '',
            'Conteúdo: dre.pdf; planilhas/*.csv (UTF-8 com BOM, separador ";", vírgula decimal); planilhas/pacote-'.$month.'.xlsx (as mesmas abas);',
            'comprovantes/ (arquivos anexados no mês); encerramento-v'.$version->version.'.json (fotografia do mês); manifesto.json (SHA-256 de cada arquivo).',
            '',
            ManagementReport::DISCLAIMER.' Valores em reais. Documentos de pessoas não são incluídos; contrapartes aparecem só pelo nome.',
            'Layouts de importação de sistemas contábeis (Domínio, Alterdata, Fortes, Contmatic) ainda não são gerados.',
        ])."\r\n";

        $manifestFiles = [];
        foreach ($files as $name => $content) {
            $manifestFiles[] = ['path' => $name, 'sha256' => hash('sha256', $content), 'bytes' => strlen($content)];
        }
        foreach ($included as $name => $doc) {
            $manifestFiles[] = ['path' => $name, 'sha256' => $doc->sha256, 'bytes' => $doc->size_bytes];
        }
        $manifest = [
            'schema' => 'barbervix.accounting_package.v1', 'export_id' => $exportId, 'generated_at' => CarbonImmutable::now()->toIso8601String(),
            'scope' => ['fiscal_entity' => $scope->entity !== null ? ['name' => $scope->label(), 'cnpj' => $scope->entity->formattedCnpj()] : null,
                'competence' => $month, 'units' => $scope->units->pluck('name')->values()->all()],
            'closing' => ['version' => $version->version, 'sha256' => $version->sha256],
            'files' => $manifestFiles, 'omitted_documents' => $omitted,
        ];

        $relative = 'exports/'.$org->id.'/'.$exportId.'.zip';
        $full = $disk->path($relative);
        $zip = new ZipArchive;
        if ($zip->open($full, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('zip_open');
        }
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        foreach ($included as $name => $doc) {
            $zip->addFromString($name, (string) Storage::disk(Document::DISK)->get($doc->path));
        }
        $zip->addFromString('manifesto.json', (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $zip->close();

        return ['path' => $relative, 'size' => (int) filesize($full), 'sha256' => (string) hash_file('sha256', $full), 'manifest' => $manifest];
    }
}
