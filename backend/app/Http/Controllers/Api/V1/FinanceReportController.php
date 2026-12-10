<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLogger;
use App\Domain\Finance\FinanceAccess;
use App\Domain\Ledger\LedgerNature;
use App\Domain\Reports\DrePdf;
use App\Domain\Reports\ManagementReport;
use App\Http\Controllers\Controller;
use App\Models\LedgerEntry;
use App\Models\Unit;
use App\Support\Export\Csv;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Painel do dono, DRE, fluxo de caixa e indicadores (1.25). Cálculo em App\Domain\Reports\ManagementReport. */
final class FinanceReportController extends Controller
{
    public function __construct(private readonly TenantContext $context, private readonly FinanceAccess $access) {}

    public function dashboard(Request $request): JsonResponse
    {
        [$report, $units, $month, $today] = $this->report($request);

        return response()->json(['data' => $report->panel($today) + ['warnings' => $report->warnings()], 'meta' => $this->meta($units, $month)]);
    }

    public function dre(Request $request): JsonResponse
    {
        [$report, $units, $month] = $this->report($request);

        return response()->json(['data' => ['lines' => $report->dre(), 'outside' => $report->outsideResult(), 'warnings' => $report->warnings()], 'meta' => $this->meta($units, $month)]);
    }

    public function cashFlow(Request $request): JsonResponse
    {
        [$report, $units, $month] = $this->report($request);

        return response()->json(['data' => $report->cashFlow(), 'meta' => $this->meta($units, $month)]);
    }

    public function indicators(Request $request): JsonResponse
    {
        [$report, $units, $month] = $this->report($request);

        return response()->json(['data' => $report->indicators(), 'meta' => $this->meta($units, $month)]);
    }

    /** F32: PDF para imprimir ou enviar. */
    public function drePdf(Request $request, AuditLogger $audit): Response
    {
        [$report, $units, $month] = $this->report($request);
        $pdf = DrePdf::render($report, $this->context->organization()->publicName(), $units->pluck('name')->implode(', '), $units->first()->timezone);
        $audit->record('finance.dre_exported', null, null, ['format' => 'PDF', 'month' => $month]);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="dre-'.$month.'.pdf"', 'Cache-Control' => 'no-store',
        ]);
    }

    /** F32: planilha CSV (";" e vírgula decimal, UTF-8 com BOM). `sheet=dre` ou `sheet=entries`. */
    public function dreCsv(Request $request, AuditLogger $audit): Response
    {
        [$report, , $month] = $this->report($request);
        $sheet = $request->query('sheet') === 'entries' ? 'entries' : 'dre';
        $money = fn (int $c) => Csv::money($c);
        $rows = [];
        if ($sheet === 'dre') {
            $rows[] = ['Conta', 'Valor (R$)', '% do movimento bruto'];
            foreach ($report->dre() as $l) {
                $rows[] = [$l['label'], $money($l['cents']), (string) $l['percent']];
            }
            $rows[] = [];
            $rows[] = ['Fora do resultado', '', ''];
            foreach ($report->outsideResult() as $o) {
                $rows[] = [$o['label'], $money($o['cents']), ''];
            }
        } else {
            $rows[] = ['Data', 'Competência', 'Liquidação', 'Unidade', 'Natureza', 'Conta', 'Descrição', 'Contraparte', 'Conta financeira', 'Resultado (R$)', 'Caixa (R$)', 'Estorno'];
            foreach ($report->entries() as $e) {
                /** @var LedgerEntry $e */
                $rows[] = [$e->occurred_on->format('d/m/Y'), $e->competence?->format('m/Y') ?? '', $e->settled_on?->format('d/m/Y') ?? '', $e->unit->name,
                    LedgerNature::from($e->nature)->label(), $e->chartAccount->code.' '.$e->chartAccount->name, $e->description,
                    $e->counterparty->name ?? '', $e->financialAccount->name ?? '', $money($e->result_cents), $money($e->cash_cents), $e->reversal_of ? 'sim' : ''];
            }
        }
        $rows[] = [];
        $rows[] = [ManagementReport::DISCLAIMER];
        $out = Csv::make($rows);
        $audit->record('finance.dre_exported', null, null, ['format' => 'CSV', 'sheet' => $sheet, 'month' => $month]);

        return response($out, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.($sheet === 'dre' ? 'dre' : 'lancamentos').'-'.$month.'.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @return array{0: ManagementReport, 1: Collection<int, Unit>, 2: string, 3: string} */
    private function report(Request $request): array
    {
        $data = $request->validate(['unit_id' => ['sometimes', 'nullable', 'uuid'], 'month' => ['sometimes', 'nullable', 'date_format:Y-m']]);
        $units = Unit::query()->when(! empty($data['unit_id']), fn ($q) => $q->whereKey($data['unit_id']))->orderBy('name')->get()
            ->filter(fn (Unit $u) => $this->access->canView($u))->values(); // F33: só as unidades que a pessoa acessa
        if ($units->isEmpty()) {
            throw ! empty($data['unit_id']) ? new NotFoundHttpException : new AuthorizationException;
        }
        $today = CarbonImmutable::now()->setTimezone($units->first()->timezone);
        $month = $data['month'] ?? $today->format('Y-m');

        return [new ManagementReport(array_values(array_map('strval', $units->modelKeys())), $month), $units, $month, $today->toDateString()];
    }

    /**
     * @param  Collection<int, Unit>  $units
     * @return array<string, mixed>
     */
    private function meta(Collection $units, string $month): array
    {
        return ['month' => $month, 'month_label' => CarbonImmutable::parse($month.'-01')->translatedFormat('F/Y'),
            'units' => $units->map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name])->values(), 'disclaimer' => ManagementReport::DISCLAIMER];
    }
}
