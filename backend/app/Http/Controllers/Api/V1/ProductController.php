<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Products\ManageStock;
use App\Actions\Products\SaveProduct;
use App\Domain\Access\Permission;
use App\Domain\Products\ProductSearch;
use App\Domain\Tabs\TabAccess;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\StockMovement;
use App\Models\Tab;
use App\Models\Unit;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Produtos e estoque (1.10). Regras em SaveProduct, ManageStock e StockLedger. */
final class ProductController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::ProductsView);
        $data = $request->validate([
            'unit_id' => ['sometimes', 'nullable', 'uuid'], 'q' => ['sometimes', 'nullable', 'string', 'max:80'],
            'code' => ['sometimes', 'nullable', 'string', 'max:64'], 'status' => ['sometimes', Rule::in(['active', 'inactive', 'all'])],
            'low' => ['sometimes', 'boolean'],
        ]);
        $units = $this->units();
        $unit = $this->pickUnit($units, $data['unit_id'] ?? null);
        $result = ProductSearch::run($unit->id, [
            'q' => $data['q'] ?? null, 'code' => $data['code'] ?? null, 'status' => $data['status'] ?? 'active', 'low' => (bool) ($data['low'] ?? false),
        ], $this->context->can(Permission::ProductsManage));

        return response()->json(['data' => $result['items'], 'meta' => [
            'exact_id' => $result['exact'],
            'unit' => ['id' => $unit->id, 'name' => $unit->name],
            'units' => array_map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name], $units),
            'allowed_actions' => array_values(array_filter([
                $this->context->can(Permission::ProductsManage) ? 'create' : null,
                $this->context->can(Permission::TabsManage) ? 'staff_consumption' : null, // consumo da equipe (1.15)
                $this->stockAllowed($unit) ? 'stock' : null,
            ])),
        ]]);
    }

    public function show(Request $request, string $product): JsonResponse
    {
        $this->authorizePermission(Permission::ProductsView);
        $model = $this->find($product);
        $units = $this->units();
        $unit = $this->pickUnit($units, $request->validate(['unit_id' => ['sometimes', 'nullable', 'uuid']])['unit_id'] ?? null);

        return response()->json(['data' => $this->detail($model, $unit, $units)]);
    }

    public function store(Request $request, SaveProduct $save): JsonResponse
    {
        $this->authorizePermission(Permission::ProductsManage);
        $product = $save(null, $this->validated($request, true));

        return response()->json(['data' => ProductSearch::row($product, 0, 0, true)], 201);
    }

    public function update(Request $request, string $product, SaveProduct $save): JsonResponse
    {
        $this->authorizePermission(Permission::ProductsManage);
        $model = $save($this->find($product), $this->validated($request, false));

        return response()->json(['data' => ProductSearch::row($model, 0, 0, true)]);
    }

    public function stock(Request $request, string $product, ManageStock $stock): JsonResponse
    {
        $model = $this->find($product);
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'kind' => ['required', Rule::in(['entry', 'count', 'loss'])],
            'quantity' => ['required', 'integer', $request->input('kind') === 'count' ? 'between:0,99999' : 'between:1,9999'],
            'unit_cost_cents' => ['sometimes', 'nullable', 'integer', 'between:0,1000000', Rule::prohibitedIf($request->input('kind') !== 'entry')],
            'reason' => [$request->input('kind') === 'entry' ? 'nullable' : 'required', 'string', 'min:3', 'max:200'],
        ], [], ['quantity' => 'quantidade', 'reason' => 'motivo', 'unit_cost_cents' => 'custo']);
        $unit = $this->unitOr404((string) $data['unit_id']);
        $quantity = (int) $data['quantity'];
        $reason = isset($data['reason']) ? trim((string) $data['reason']) : null;
        match ($data['kind']) {
            'entry' => $stock->entry($model, $unit, $quantity, isset($data['unit_cost_cents']) ? (int) $data['unit_cost_cents'] : null, $reason ?: null),
            'count' => $stock->count($model, $unit, $quantity, (string) $reason),
            default => $stock->loss($model, $unit, $quantity, (string) $reason),
        };

        return response()->json(['data' => $this->detail($model->fresh() ?? $model, $unit, $this->units())], 201);
    }

    public function minimum(Request $request, string $product, ManageStock $stock): JsonResponse
    {
        $model = $this->find($product);
        $data = $request->validate(['unit_id' => ['required', 'uuid'], 'min_quantity' => ['required', 'integer', 'between:0,9999']], [], ['min_quantity' => 'estoque mínimo']);
        $unit = $this->unitOr404((string) $data['unit_id']);
        $stock->setMinimum($model, $unit, (int) $data['min_quantity']);

        return response()->json(['data' => $this->detail($model, $unit, $this->units())]);
    }

    /** Busca para vender na comanda: só quem pode lançar itens nela (E9, E16). */
    public function forTab(Request $request, string $tab, TabAccess $access): JsonResponse
    {
        $model = Tab::query()->with(['unit', 'items'])->find($tab);
        if ($model === null || ! $access->canView($model)) {
            throw new NotFoundHttpException;
        }
        if (! $access->canEditItems($model)) {
            return response()->json(['error' => ['code' => 'tab_not_open', 'message' => 'A comanda não está aberta para lançar itens.']], 409);
        }
        $data = $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:80'], 'code' => ['sometimes', 'nullable', 'string', 'max:64']]);
        $result = ProductSearch::run($model->unit_id, ['q' => $data['q'] ?? null, 'code' => $data['code'] ?? null, 'status' => 'active', 'for_sale' => true], false);

        return response()->json(['data' => $result['items'], 'meta' => ['exact_id' => $result['exact']]]);
    }

    /**
     * @param  list<Unit>  $units
     * @return array<string, mixed>
     */
    private function detail(Product $product, Unit $unit, array $units): array
    {
        $withCost = $this->context->can(Permission::ProductsManage);
        $stocks = ProductStock::query()->where('product_id', $product->id)->get()->keyBy('unit_id');
        $current = $stocks->get($unit->id);
        $tz = $unit->timezone;
        $movements = StockMovement::query()->with(['author', 'tab'])->where('product_id', $product->id)->where('unit_id', $unit->id)
            ->orderByDesc('created_at')->limit(50)->get();

        return ProductSearch::row($product, (int) $current?->quantity, (int) $current?->min_quantity, $withCost) + [
            'unit' => ['id' => $unit->id, 'name' => $unit->name],
            'units' => array_map(fn (Unit $u) => [
                'id' => $u->id, 'name' => $u->name, 'quantity' => (int) $stocks->get($u->id)?->quantity,
                'level_label' => ProductStock::levelLabel(ProductStock::level((int) $stocks->get($u->id)?->quantity, (int) $stocks->get($u->id)?->min_quantity)),
            ], $units),
            'movements' => array_values($movements->map(fn (StockMovement $m) => [
                'id' => $m->id, 'kind' => $m->kind, 'kind_label' => StockMovement::kindLabel($m->kind),
                'quantity' => $m->quantity, 'quantity_label' => ($m->quantity > 0 ? '+' : '').$m->quantity,
                'balance_after' => $m->balance_after, 'reason' => $m->reason,
                'tab_label' => $m->tab ? '#'.$m->tab->number : null,
                'cost_label' => $withCost && $m->unit_cost_cents !== null ? Money::format($m->unit_cost_cents) : null,
                'by' => $m->author?->name, 'time' => CarbonImmutable::instance($m->created_at)->setTimezone($tz)->format('d/m H:i'),
            ])->all()),
            'allowed_actions' => array_values(array_filter([
                $withCost ? 'edit' : null, $this->stockAllowed($unit) ? 'stock' : null,
            ])),
        ];
    }

    /** @return array{name?: string, barcode?: string|null, price_cents?: int|null, cost_cents?: int|null, staff_price_cents?: int|null, status?: string, usage?: string} */
    private function validated(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        /** @var array{name?: string, barcode?: string|null, price_cents?: int|null, cost_cents?: int|null, staff_price_cents?: int|null, status?: string, usage?: string} */
        return $request->validate([
            'name' => [$required, 'string', 'min:2', 'max:80'],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:64'],
            'usage' => ['sometimes', Rule::in([Product::SALE, Product::SUPPLY, Product::BOTH])],
            'price_cents' => [$creating ? 'required_unless:usage,supply' : 'sometimes', 'nullable', 'integer', 'between:1,1000000'],
            'cost_cents' => ['sometimes', 'nullable', 'integer', 'between:0,1000000'],
            'staff_price_cents' => ['sometimes', 'nullable', 'integer', 'between:0,1000000'],
            'status' => ['sometimes', Rule::in([Product::ACTIVE, Product::INACTIVE])],
        ], [], ['name' => 'nome', 'barcode' => 'código', 'price_cents' => 'preço', 'cost_cents' => 'custo', 'staff_price_cents' => 'preço para a equipe', 'usage' => 'uso']);
    }

    private function stockAllowed(Unit $unit): bool
    {
        return $this->context->can(Permission::StockManage) && $this->context->canAccessUnit($unit);
    }

    private function find(string $id): Product
    {
        return Product::query()->find($id) ?? throw new NotFoundHttpException;
    }

    /** @return list<Unit> */
    private function units(): array
    {
        $ids = $this->context->accessibleUnitIds();

        return array_values(Unit::query()->where('status', Unit::STATUS_ACTIVE)
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids ?? []))->orderBy('name')->get()->all());
    }

    /** @param  list<Unit>  $units */
    private function pickUnit(array $units, ?string $id): Unit
    {
        $unit = $id === null ? ($units[0] ?? null) : collect($units)->firstWhere('id', $id);

        return $unit ?? throw new NotFoundHttpException;
    }

    private function unitOr404(string $id): Unit
    {
        $unit = Unit::query()->find($id);
        if ($unit === null || ! $this->context->canAccessUnit($unit)) {
            throw new NotFoundHttpException;
        }

        return $unit;
    }
}
