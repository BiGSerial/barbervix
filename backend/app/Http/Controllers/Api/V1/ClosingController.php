<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Accounting\ManageClosing;
use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
use App\Domain\Closing\ClosingChecklist;
use App\Domain\Closing\ClosingScope;
use App\Http\Controllers\Controller;
use App\Models\FiscalEntity;
use App\Models\PeriodClosing;
use App\Models\PeriodClosingEvent;
use App\Models\PeriodClosingVersion;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Encerramento mensal (1.29). Regras em App\Actions\Accounting\ManageClosing. */
final class ClosingController extends Controller
{
    /** ação => permissão */
    private const PERMISSIONS = [
        'review' => Permission::AccountingClose, 'back_to_open' => Permission::AccountingClose, 'close' => Permission::AccountingClose,
        'deliver' => Permission::AccountingClose, 'validate' => Permission::AccountingReview, 'return' => Permission::AccountingReview,
        'reopen' => Permission::AccountingReopen,
    ];

    public function __construct(private readonly TenantContext $context, private readonly ManageClosing $manage) {}

    /** Empresas (CNPJ) do mês com a situação do encerramento. */
    public function index(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::AccountingView);
        $month = $request->validate(['month' => ['sometimes', 'nullable', 'date_format:Y-m']])['month'] ?? CarbonImmutable::now('America/Sao_Paulo')->subMonthNoOverflow()->format('Y-m');
        $entities = FiscalEntity::query()->orderBy('legal_name')->get();
        $scopes = $entities->map(fn (FiscalEntity $e) => ClosingScope::for($e, $month));
        if (Unit::query()->whereNull('fiscal_entity_id')->exists()) {
            $scopes->push(ClosingScope::for(null, $month));
        }
        $closings = PeriodClosing::query()->whereDate('competence', $month.'-01')->get();

        return response()->json(['data' => $scopes->filter(fn (ClosingScope $s) => $s->units->isNotEmpty() && $this->canSee($s))->map(function (ClosingScope $s) use ($closings) {
            $c = $closings->first(fn (PeriodClosing $c) => $c->fiscal_entity_id === $s->entity?->id);

            return ['fiscal_entity_id' => $s->entity->id ?? 'none', 'label' => $s->label(), 'cnpj' => $s->entity?->formattedCnpj(),
                'units' => $s->units->pluck('name')->values(), 'status' => $c->status ?? PeriodClosing::OPEN,
                'status_label' => PeriodClosing::LABELS[$c->status ?? PeriodClosing::OPEN], 'version' => $c->version ?? 0];
        })->values(), 'meta' => ['month' => $month]]);
    }

    /** Portal do contador (1.30): últimos 12 meses das empresas que a pessoa vê, com o que aguarda ação. */
    public function overview(): JsonResponse
    {
        $this->authorizePermission(Permission::AccountingView);
        $since = CarbonImmutable::now('America/Sao_Paulo')->startOfMonth()->subMonths(12)->toDateString();
        $entities = FiscalEntity::query()->get()->keyBy('id');
        $rows = PeriodClosing::query()->whereDate('competence', '>=', $since)->orderByDesc('competence')->get()
            ->map(fn (PeriodClosing $c) => [$c, ClosingScope::for($c->fiscal_entity_id !== null ? $entities[$c->fiscal_entity_id] ?? null : null, $c->competence->format('Y-m'))])
            ->filter(fn (array $p) => $p[1]->units->isNotEmpty() && $this->canSee($p[1]))
            ->map(fn (array $p) => [
                'fiscal_entity_id' => $p[0]->fiscal_entity_id ?? 'none', 'label' => $p[1]->label(), 'month' => $p[0]->competence->format('Y-m'),
                'month_label' => $p[0]->competence->format('m/Y'), 'status' => $p[0]->status, 'status_label' => PeriodClosing::LABELS[$p[0]->status], 'version' => $p[0]->version,
                'awaiting' => $p[0]->status === PeriodClosing::DELIVERED && $this->context->can(Permission::AccountingReview),
            ])->values();

        return response()->json(['data' => $rows, 'meta' => [
            'awaiting' => $rows->where('awaiting', true)->count(),
            'can_review' => $this->context->can(Permission::AccountingReview), 'can_export' => $this->context->can(Permission::AccountingExport),
        ]]);
    }

    public function show(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::AccountingView);
        $scope = $this->scope($request);
        $closing = ManageClosing::find($scope);
        $status = $closing->status ?? PeriodClosing::OPEN;
        $locked = $closing !== null && $closing->locked();
        $current = $closing?->current_version_id !== null ? PeriodClosingVersion::query()->whereKey($closing->current_version_id)->first() : null;
        $actions = array_values(array_filter(array_keys(ManageClosing::TRANSITIONS), fn (string $a) => in_array($status, ManageClosing::TRANSITIONS[$a][0], true)
            && $this->context->can(self::PERMISSIONS[$a])));

        return response()->json(['data' => [
            'label' => $scope->label(), 'cnpj' => $scope->entity?->formattedCnpj(), 'month_label' => $scope->month->format('m/Y'),
            'units' => $scope->units->pluck('name')->values(), 'status' => $status, 'status_label' => PeriodClosing::LABELS[$status], 'version' => $closing->version ?? 0,
            // encerrado: vale a fotografia; aberto: checklist ao vivo
            'checklist' => $locked && $current !== null ? ($current->snapshot['checklist'] ?? []) : ClosingChecklist::run($scope),
            'checklist_source' => $locked ? 'snapshot' : 'live',
            'snapshot' => $current !== null ? ['dre' => $current->snapshot['dre'] ?? [], 'counts' => $current->snapshot['counts'] ?? [], 'cash_flow' => $current->snapshot['cash_flow'] ?? []] : null,
            'versions' => $closing === null ? [] : PeriodClosingVersion::query()->with('author')->where('closing_id', $closing->id)->orderByDesc('version')->get()
                ->map(fn (PeriodClosingVersion $v) => ['id' => $v->id, 'version' => $v->version, 'sha256' => $v->sha256, 'note' => $v->note,
                    'author' => $v->author->name ?? null, 'created_label' => $v->created_at->setTimezone('America/Sao_Paulo')->format('d/m/Y H:i'),
                    'download_url' => "/api/v1/organizations/{$v->organization_id}/finance/closings/versions/{$v->id}"])->values(),
            'events' => $closing === null ? [] : PeriodClosingEvent::query()->with('author')->where('closing_id', $closing->id)->orderByDesc('created_at')->get()
                ->map(fn (PeriodClosingEvent $e) => ['action' => $e->action, 'to_label' => PeriodClosing::LABELS[$e->to_status], 'version' => $e->version, 'note' => $e->note,
                    'author' => $e->author->name ?? null, 'created_label' => $e->created_at->setTimezone('America/Sao_Paulo')->format('d/m/Y H:i')])->values(),
            'allowed_actions' => $actions,
        ]]);
    }

    public function transition(Request $request, string $action): JsonResponse
    {
        if (! isset(self::PERMISSIONS[$action])) {
            throw new NotFoundHttpException;
        }
        $this->authorizePermission(self::PERMISSIONS[$action]);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:300']], [], ['note' => 'motivo'])['note'] ?? null;
        $closing = $this->manage->apply($this->scope($request), $action, $note, $request->user());

        return response()->json(['data' => ['status' => $closing->status, 'status_label' => PeriodClosing::LABELS[$closing->status], 'version' => $closing->version]]);
    }

    /** JSON da versão encerrada (com o hash), para guardar ou conferir. */
    public function version(string $version, AuditLogger $audit): Response
    {
        $this->authorizePermission(Permission::AccountingExport);
        $v = PeriodClosingVersion::query()->whereKey($version)->first() ?? throw new NotFoundHttpException;
        $closing = PeriodClosing::query()->whereKey($v->closing_id)->firstOrFail();
        $scope = ClosingScope::for($closing->fiscal_entity_id !== null ? FiscalEntity::query()->whereKey($closing->fiscal_entity_id)->first() : null, $closing->competence->format('Y-m'));
        if (! $this->canSee($scope)) {
            throw new NotFoundHttpException;
        }
        $audit->record('closing.version_downloaded', $closing, null, ['version' => $v->version]);

        return response((string) json_encode(['sha256' => $v->sha256, 'snapshot' => $v->snapshot], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 200, [
            'Content-Type' => 'application/json; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="encerramento-'.$closing->competence->format('Y-m').'-v'.$v->version.'.json"',
            'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function scope(Request $request): ClosingScope
    {
        $data = $request->validate(['fiscal_entity_id' => ['required', 'string', Rule::when($request->input('fiscal_entity_id') !== 'none', ['uuid'])], 'month' => ['required', 'date_format:Y-m']]);
        $entity = $data['fiscal_entity_id'] === 'none' ? null : (FiscalEntity::query()->whereKey($data['fiscal_entity_id'])->first() ?? throw new NotFoundHttpException);
        $scope = ClosingScope::for($entity, $data['month']);
        if ($scope->units->isEmpty() || ! $this->canSee($scope)) {
            throw new NotFoundHttpException;
        }

        return $scope;
    }

    /** O encerramento cobre a empresa inteira: só quem acessa todas as unidades dela. */
    private function canSee(ClosingScope $scope): bool
    {
        $accessible = $this->context->accessibleUnitIds();

        return $accessible === null || array_diff($scope->unitIds(), $accessible) === [];
    }
}
