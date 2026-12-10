<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Finance\ManageReconciliation;
use App\Domain\Access\Permission;
use App\Domain\Ledger\LedgerNature;
use App\Http\Controllers\Controller;
use App\Models\FinancialAccount;
use App\Models\LedgerEntry;
use App\Models\ReconciliationMatch;
use App\Models\StatementImport;
use App\Models\StatementLine;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Conciliação (1.28). Regras em App\Actions\Finance\ManageReconciliation. */
final class ReconciliationController extends Controller
{
    public function __construct(private readonly TenantContext $context, private readonly ManageReconciliation $manage) {}

    /** Conta, mês, linhas do extrato com sugestões e lançamentos ainda não conferidos. */
    public function index(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::FinanceView);
        $data = $request->validate(['financial_account_id' => ['required', 'uuid'], 'month' => ['sometimes', 'nullable', 'date_format:Y-m'], 'status' => ['sometimes', 'nullable', 'in:pending,matched,ignored']]);
        $account = $this->account($data['financial_account_id']);
        $tz = $account->unit !== null ? $account->unit->timezone : 'America/Sao_Paulo';
        $month = CarbonImmutable::parse(($data['month'] ?? CarbonImmutable::now($tz)->format('Y-m')).'-01');
        $from = $month->toDateString();
        $to = $month->endOfMonth()->toDateString();
        $lines = StatementLine::query()->where('financial_account_id', $account->id)->where('status', '!=', StatementLine::STAGED)
            ->whereBetween('posted_on', [$from, $to])->when(! empty($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->orderBy('posted_on')->orderBy('created_at')->get();
        $pending = $lines->where('status', StatementLine::PENDING);
        $suggestions = $this->manage->suggestions($account, $pending->values());
        $window = ManageReconciliation::WINDOW_DAYS;
        $entries = $this->manage->openEntries($account)->with('chartAccount')
            ->whereBetween('settled_on', [$month->subDays($window)->toDateString(), $month->endOfMonth()->addDays($window)->toDateString()])
            ->orderBy('settled_on')->limit(500)->get();
        $all = StatementLine::query()->where('financial_account_id', $account->id)->where('status', '!=', StatementLine::STAGED)->whereBetween('posted_on', [$from, $to]);
        $can = $this->context->can(Permission::ReconciliationManage);

        return response()->json(['data' => [
            'lines' => $lines->map(fn (StatementLine $l) => [
                'id' => $l->id, 'date_label' => $l->posted_on->format('d/m/Y'), 'amount_cents' => $l->amount_cents, 'amount_label' => Money::format($l->amount_cents),
                'description' => $l->description, 'reference' => $l->reference, 'status' => $l->status, 'ignore_reason' => $l->ignore_reason, 'match_id' => $l->match_id,
                'suggestions' => $suggestions[$l->id] ?? [],
                'allowed_actions' => ! $can ? [] : match ($l->status) {
                    StatementLine::PENDING => ['match', 'ignore'], StatementLine::IGNORED => ['restore'], StatementLine::MATCHED => ['undo'], default => []
                },
            ])->values(),
            'entries' => $entries->map(fn (LedgerEntry $e) => [
                'id' => $e->id, 'date_label' => $e->settled_on?->format('d/m/Y'), 'amount_cents' => $e->cash_cents, 'amount_label' => Money::format($e->cash_cents),
                'description' => $e->description, 'nature_label' => LedgerNature::from($e->nature)->label(),
            ])->values(),
            'summary' => [
                'pending' => (clone $all)->where('status', StatementLine::PENDING)->count(), 'matched' => (clone $all)->where('status', StatementLine::MATCHED)->count(),
                'ignored' => (clone $all)->where('status', StatementLine::IGNORED)->count(),
                'statement_net_label' => Money::format((int) (clone $all)->sum('amount_cents')),
                'ledger_net_label' => Money::format((int) LedgerEntry::query()->where('financial_account_id', $account->id)->whereBetween('settled_on', [$from, $to])->sum('cash_cents')),
            ],
            'imports' => StatementImport::query()->where('financial_account_id', $account->id)->orderByDesc('created_at')->limit(10)->get()->map(fn (StatementImport $i) => $this->presentImport($i))->values(),
        ], 'meta' => ['month' => $month->format('Y-m'), 'account' => ['id' => $account->id, 'name' => $account->name, 'unit_id' => $account->unit_id], 'can_manage' => $can,
            'notice' => 'Conferência entre o extrato e o registro. Nada aqui movimenta dinheiro nem acessa o banco.']]);
    }

    public function import(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::ReconciliationManage);
        $data = $request->validate([
            'financial_account_id' => ['required', 'uuid'], 'file' => ['required', 'file', 'max:10240'], 'mapping' => ['sometimes', 'nullable', 'array'],
            'mapping.date' => ['nullable', 'integer', 'min:0'], 'mapping.amount' => ['nullable', 'integer', 'min:0'], 'mapping.debit' => ['nullable', 'integer', 'min:0'],
            'mapping.credit' => ['nullable', 'integer', 'min:0'], 'mapping.description' => ['nullable', 'integer', 'min:0'], 'mapping.reference' => ['nullable', 'integer', 'min:0'],
            'mapping.date_format' => ['nullable', 'in:d/m/Y,Y-m-d,m/d/Y,d/m/y'], 'mapping.has_header' => ['nullable', 'boolean'],
        ], [], ['file' => 'arquivo']);
        $import = $this->manage->import($this->account($data['financial_account_id']), $request->file('file'), $data['mapping'] ?? null, $request->user());

        return response()->json(['data' => $this->presentImport($import, true)], 201);
    }

    public function confirm(Request $request, string $import): JsonResponse
    {
        $this->authorizePermission(Permission::ReconciliationManage);
        $data = $request->validate(['confirm_account' => ['sometimes', 'boolean']]);

        return response()->json(['data' => $this->presentImport($this->manage->confirm($this->findImport($import), (bool) ($data['confirm_account'] ?? false), $request->user()))]);
    }

    public function cancel(string $import): JsonResponse
    {
        $this->authorizePermission(Permission::ReconciliationManage);

        return response()->json(['data' => $this->presentImport($this->manage->cancel($this->findImport($import)))]);
    }

    public function match(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::ReconciliationManage);
        $data = $request->validate([
            'financial_account_id' => ['required', 'uuid'], 'line_ids' => ['required', 'array', 'min:1', 'max:200'], 'line_ids.*' => ['uuid'],
            'entry_ids' => ['present', 'array', 'max:200'], 'entry_ids.*' => ['uuid'],
            'adjustment' => ['sometimes', 'nullable', 'array'], 'adjustment.description' => ['required_with:adjustment', 'string', 'min:3', 'max:120'], 'adjustment.unit_id' => ['nullable', 'uuid'],
            'note' => ['nullable', 'string', 'max:200'],
        ], [], ['adjustment.description' => 'justificativa']);
        $account = $this->account($data['financial_account_id']);
        if (isset($data['adjustment']['unit_id']) && $this->context->accessibleUnit($data['adjustment']['unit_id']) === null) {
            throw new NotFoundHttpException;
        }
        $match = $this->manage->match($account, array_values($data['line_ids']), array_values($data['entry_ids']), $data['adjustment'] ?? null, $data['note'] ?? null, $request->user());

        return response()->json(['data' => ['id' => $match->id, 'lines_label' => Money::format($match->lines_cents), 'entries_label' => Money::format($match->entries_cents)]], 201);
    }

    public function undo(Request $request, string $match): JsonResponse
    {
        $this->authorizePermission(Permission::ReconciliationManage);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']], [], ['reason' => 'motivo']);
        $model = ReconciliationMatch::query()->whereKey($match)->first() ?? throw new NotFoundHttpException;
        $this->account($model->financial_account_id);
        $this->manage->undo($model, $data['reason'], $request->user());

        return response()->json(['data' => ['id' => $model->id, 'undone' => true]]);
    }

    public function ignore(Request $request, string $line): JsonResponse
    {
        $this->authorizePermission(Permission::ReconciliationManage);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']], [], ['reason' => 'motivo']);
        $model = $this->findLine($line);

        return response()->json(['data' => ['id' => $this->manage->ignore($model, $data['reason'])->id, 'status' => StatementLine::IGNORED]]);
    }

    public function restore(string $line): JsonResponse
    {
        $this->authorizePermission(Permission::ReconciliationManage);

        return response()->json(['data' => ['id' => $this->manage->ignore($this->findLine($line), null)->id, 'status' => StatementLine::PENDING]]);
    }

    private function account(string $id): FinancialAccount
    {
        $account = FinancialAccount::query()->with('unit')->whereKey($id)->first();
        $all = $this->context->accessibleUnitIds() === null;
        // conta da organização (sem unidade) só para quem acessa todas as unidades
        if ($account === null || ($account->unit_id === null ? ! $all : $this->context->accessibleUnit($account->unit_id) === null)) {
            throw new NotFoundHttpException;
        }

        return $account;
    }

    private function findImport(string $id): StatementImport
    {
        $import = StatementImport::query()->whereKey($id)->first() ?? throw new NotFoundHttpException;
        $this->account($import->financial_account_id);

        return $import;
    }

    private function findLine(string $id): StatementLine
    {
        $line = StatementLine::query()->whereKey($id)->first() ?? throw new NotFoundHttpException;
        $this->account($line->financial_account_id);

        return $line;
    }

    /** @return array<string, mixed> */
    private function presentImport(StatementImport $i, bool $withLines = false): array
    {
        return [
            'id' => $i->id, 'format' => strtoupper($i->format), 'status' => $i->status,
            'status_label' => match ($i->status) {
                StatementImport::PREVIEW => 'Prévia', StatementImport::CONFIRMED => 'Confirmada', default => 'Cancelada'
            },
            'period_label' => $i->period_from->format('d/m/Y').' a '.$i->period_to->format('d/m/Y'), 'account_ref' => $i->account_ref !== null ? '••••'.$i->account_ref : null,
            'account_mismatch' => $i->account_mismatch, 'lines_count' => $i->lines_count, 'duplicates_count' => $i->duplicates_count,
            'credits_label' => Money::format($i->credits_cents), 'debits_label' => Money::format($i->debits_cents),
            'created_label' => $i->created_at->format('d/m/Y H:i'),
            'lines' => $withLines ? $i->lines()->orderBy('posted_on')->limit(50)->get()->map(fn (StatementLine $l) => [
                'date_label' => $l->posted_on->format('d/m/Y'), 'amount_label' => Money::format($l->amount_cents), 'description' => $l->description, 'duplicate' => $l->duplicate,
            ])->values() : null,
        ];
    }
}
