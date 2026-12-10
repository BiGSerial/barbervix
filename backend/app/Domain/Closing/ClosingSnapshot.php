<?php

namespace App\Domain\Closing;

use App\Domain\Reports\ManagementReport;
use App\Models\LedgerEntry;
use App\Models\Tab;
use Carbon\CarbonImmutable;

/**
 * Fotografia do mês encerrado (1.29): DRE, fora do resultado, fluxo de caixa, contagens e o resumo
 * dos lançamentos (hash da lista ordenada), com SHA-256 do JSON canônico.
 */
final class ClosingSnapshot
{
    /**
     * @param  list<array<string, mixed>>  $checklist
     * @return array{snapshot: array<string, mixed>, sha256: string}
     */
    public static function build(ClosingScope $scope, array $checklist, int $version, ?string $datasetSha256 = null): array
    {
        $units = $scope->unitIds();
        $month = $scope->month->format('Y-m');
        $report = new ManagementReport($units, $month);
        $from = $scope->month->toDateString();
        $to = $scope->month->endOfMonth()->toDateString();
        $entries = LedgerEntry::query()->whereIn('unit_id', $units)
            ->where(fn ($q) => $q->whereDate('competence', $from)->orWhereBetween('settled_on', [$from, $to]))
            ->orderBy('id')->get(['id', 'event_key', 'result_cents', 'cash_cents']);
        $digest = hash('sha256', $entries->map(fn (LedgerEntry $e) => $e->id.'|'.$e->event_key.'|'.$e->result_cents.'|'.$e->cash_cents)->implode("\n"));
        $flow = $report->cashFlow();

        $snapshot = [
            'schema' => 'barbervix.closing.v1',
            'version' => $version,
            'scope' => [
                'fiscal_entity' => $scope->entity !== null ? ['id' => $scope->entity->id, 'name' => $scope->entity->label(), 'cnpj' => $scope->entity->formattedCnpj()] : null,
                'competence' => $month,
                'units' => $scope->units->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values()->all(),
            ],
            'dre' => array_map(fn ($l) => ['key' => $l['key'], 'label' => $l['label'], 'cents' => $l['cents']], $report->dre()),
            'outside_result' => array_map(fn ($o) => ['label' => $o['label'], 'cents' => $o['cents']], $report->outsideResult()),
            'cash_flow' => ['opening' => $flow['opening_label'], 'in' => $flow['in_label'], 'out' => $flow['out_label'], 'closing' => $flow['closing_label']],
            'counts' => [
                'paid_tabs' => Tab::query()->whereIn('unit_id', $units)->where('status', Tab::PAID)->whereBetween('business_date', [$from, $to])->count(),
                'ledger_entries' => $entries->count(),
                'result_cents' => (int) $entries->sum('result_cents'),
                'cash_cents' => (int) $entries->sum('cash_cents'),
            ],
            'ledger_digest' => $digest,
            // dados congelados que o pacote do contador usa (o hash da versão cobre o conteúdo deles)
            'dataset_sha256' => $datasetSha256,
            'checklist' => $checklist,
            'disclaimer' => ManagementReport::DISCLAIMER,
            'generated_at' => CarbonImmutable::now()->toIso8601String(),
        ];

        return ['snapshot' => $snapshot, 'sha256' => hash('sha256', self::canonical($snapshot))];
    }

    /**
     * JSON canônico (chaves ordenadas, sem escapes de barra/unicode) para o hash ser reproduzível.
     *
     * @param  array<string, mixed>  $data
     */
    public static function canonical(array $data): string
    {
        $sort = function ($v) use (&$sort) {
            if (is_array($v)) {
                if (! array_is_list($v)) {
                    ksort($v);
                }

                return array_map($sort, $v);
            }

            return $v;
        };

        return (string) json_encode($sort($data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
