<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tabs\ManageTab;
use App\Actions\Tabs\SetFiscalParties;
use App\Domain\Access\Permission;
use App\Domain\Tabs\TabAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\TabChangeRequest;
use App\Http\Resources\TabResource;
use App\Models\Tab;
use App\Models\TabItem;
use App\Models\Unit;
use App\Models\Visit;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Comandas (entrega 1.6). Controller só autoriza, valida e serializa; regras em ManageTab. */
final class TabController extends Controller
{
    private const WITH = ['unit', 'visit', 'client', 'professional', 'items.professional', 'payments.author', 'payer', 'taxTaker'];

    public function __construct(private readonly TenantContext $context, private readonly TabAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['sometimes', 'uuid'],
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'status' => ['sometimes', Rule::in(['open', 'closed', 'paid', 'cancelled', 'all'])],
            'q' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        $units = array_values(array_filter(
            $this->context->accessibleUnitIds() === null ? Unit::query()->where('status', 'active')->orderBy('name')->get()->all()
                : Unit::query()->whereKey($this->context->accessibleUnitIds())->where('status', 'active')->orderBy('name')->get()->all(),
            fn ($u) => $this->access->canViewUnit($u),
        ));
        if ($units === []) {
            throw new AccessDeniedHttpException;
        }
        $unit = isset($data['unit_id']) ? collect($units)->firstWhere('id', $data['unit_id']) : $units[0];
        if ($unit === null) {
            throw new NotFoundHttpException;
        }
        $date = $data['date'] ?? CarbonImmutable::now()->setTimezone($unit->timezone)->toDateString();
        $status = $data['status'] ?? 'all';
        $q = trim((string) ($data['q'] ?? ''));

        $tabs = Tab::query()->with(self::WITH)->where('unit_id', $unit->id)->where('business_date', $date)
            ->when($status !== 'all', fn ($w) => $w->where('status', $status))
            ->when($this->access->ownOnly(), fn ($w) => $w->where('professional_id', $this->access->ownProfessionalId()))
            ->when($q !== '', fn ($w) => ctype_digit(ltrim($q, '#'))
                ? $w->where('number', (int) ltrim($q, '#'))
                : $w->where(fn ($n) => $n->where('walk_in_name', 'ilike', '%'.addcslashes($q, '%_\\').'%')
                    ->orWhereHas('client', fn ($c) => $c->where('name', 'ilike', '%'.addcslashes($q, '%_\\').'%'))))
            ->orderByDesc('number')->limit(200)->get();

        return response()->json([
            'data' => $tabs->map(function (Tab $t) use ($request) {
                $r = new TabResource($t);
                $r->summary = true;

                return $r->toArray($request);
            })->values(),
            'meta' => ['unit' => ['id' => $unit->id, 'name' => $unit->name], 'date' => $date,
                'units' => array_map(fn ($u) => ['id' => $u->id, 'name' => $u->name], $units)],
        ]);
    }

    public function show(string $tab): TabResource
    {
        return new TabResource($this->find($tab));
    }

    public function store(Request $request, ManageTab $manage): JsonResponse
    {
        $data = $request->validate(['visit_id' => ['required', 'uuid']]);
        $visit = Visit::query()->with(['unit', 'appointment.items'])->whereKey((string) $data['visit_id'])->first();
        if ($visit === null || ! $this->context->canAccessUnit($visit->unit)) {
            throw new NotFoundHttpException;
        }
        $tab = $manage->open($visit);

        return (new TabResource($tab->fresh(self::WITH)))->response()->setStatusCode($tab->wasRecentlyCreated ? 201 : 200);
    }

    public function addItem(TabChangeRequest $request, string $tab, ManageTab $manage): JsonResponse
    {
        $model = $this->find($tab);
        /** @var array{id?: string|null, service_id?: string|null, product_id?: string|null, professional_id?: string|null, quantity?: int} $data */
        $data = $request->safe()->except('version');
        $manage->addItem($model, (int) $request->validated('version'), $data);

        return $this->fresh($model, 201);
    }

    public function updateItem(TabChangeRequest $request, string $tab, string $item, ManageTab $manage): JsonResponse
    {
        $model = $this->find($tab);
        $manage->changeProfessional($model, $this->item($model, $item), (int) $request->validated('version'), (string) $request->validated('professional_id'));

        return $this->fresh($model);
    }

    public function removeItem(TabChangeRequest $request, string $tab, string $item, ManageTab $manage): JsonResponse
    {
        $model = $this->find($tab);
        $manage->removeItem($model, $this->item($model, $item), (int) $request->validated('version'));

        return $this->fresh($model);
    }

    public function adjustItem(TabChangeRequest $request, string $tab, string $item, ManageTab $manage): JsonResponse
    {
        $model = $this->find($tab);
        $manage->adjustItem($model, $this->item($model, $item), (int) $request->validated('version'), $request->discount(),
            (bool) $request->validated('courtesy'), (string) $request->validated('reason'));

        return $this->fresh($model);
    }

    public function adjust(TabChangeRequest $request, string $tab, ManageTab $manage): JsonResponse
    {
        $model = $this->find($tab);
        $manage->adjust($model, (int) $request->validated('version'), $request->discount(), (int) $request->validated('surcharge_cents'), (string) $request->validated('reason'));

        return $this->fresh($model);
    }

    public function close(TabChangeRequest $request, string $tab, ManageTab $manage): JsonResponse
    {
        $model = $this->find($tab);
        $manage->close($model, (int) $request->validated('version'));

        return $this->fresh($model);
    }

    public function reopen(TabChangeRequest $request, string $tab, ManageTab $manage): JsonResponse
    {
        $model = $this->find($tab);
        $manage->reopen($model, (int) $request->validated('version'));

        return $this->fresh($model);
    }

    public function cancel(TabChangeRequest $request, string $tab, ManageTab $manage): JsonResponse
    {
        $model = $this->find($tab);
        $manage->cancel($model, (int) $request->validated('version'), (string) $request->validated('reason'));

        return $this->fresh($model);
    }

    /** Pagador e tomador fiscal (1.24a). */
    public function fiscalParties(Request $request, string $tab, SetFiscalParties $set): JsonResponse
    {
        $model = $this->find($tab);
        if (! $this->access->canManage($model->unit) || ! app(TenantContext::class)->can(Permission::CounterpartiesManage)) {
            throw new AuthorizationException('Você não tem permissão para identificar o pagador ou o tomador.');
        }
        $data = $request->validate([
            'payer_counterparty_id' => ['present', 'nullable', 'uuid'], 'tax_taker_counterparty_id' => ['present', 'nullable', 'uuid'],
        ]);
        $set($model, $data['payer_counterparty_id'] ?? null, $data['tax_taker_counterparty_id'] ?? null);

        return $this->fresh($model);
    }

    private function find(string $id): Tab
    {
        $tab = Tab::query()->with(self::WITH)->find($id);
        if ($tab === null || ! $this->access->canView($tab)) {
            throw new NotFoundHttpException;
        }

        return $tab;
    }

    private function item(Tab $tab, string $id): TabItem
    {
        return $tab->items->firstWhere('id', $id) ?? throw new NotFoundHttpException;
    }

    private function fresh(Tab $tab, int $status = 200): JsonResponse
    {
        return (new TabResource($tab->fresh(self::WITH)))->response()->setStatusCode($status);
    }
}
