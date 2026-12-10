<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Products\ManageStock;
use App\Actions\Products\ReceiveGoods;
use App\Actions\Products\RepriceProducts;
use App\Actions\Products\SaveProduct;
use App\Actions\Products\UpdatePricingPolicy;
use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
use App\Domain\Products\Pricing;
use App\Domain\Products\ProductSearch;
use App\Domain\Products\RestockForecast;
use App\Domain\Tabs\TabAccess;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductStock;
use App\Models\StockMovement;
use App\Models\Tab;
use App\Models\Unit;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
            'low' => ['sometimes', 'boolean'], 'restock' => ['sometimes', 'boolean'],
            'category' => ['sometimes', 'nullable', 'string', 'max:36'],
        ]);
        $units = $this->units();
        $unit = $this->pickUnit($units, $data['unit_id'] ?? null);
        $result = ProductSearch::run($unit->id, [
            'q' => $data['q'] ?? null, 'code' => $data['code'] ?? null, 'status' => $data['status'] ?? 'active', 'low' => (bool) ($data['low'] ?? false),
            'restock' => (bool) ($data['restock'] ?? false),
            'category' => isset($data['category']) && ($data['category'] === 'none' || Str::isUuid($data['category'])) ? $data['category'] : null,
        ], $this->context->can(Permission::ProductsManage));

        return response()->json(['data' => $result['items'], 'meta' => [
            'exact_id' => $result['exact'],
            'unit' => ['id' => $unit->id, 'name' => $unit->name],
            'units' => array_map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name], $units),
            'categories' => $this->categoryRows(false),
            'allowed_actions' => array_values(array_filter([
                $this->context->can(Permission::ProductsManage) ? 'create' : null,
                $this->context->can(Permission::ProductsManage) ? 'pricing' : null, // regras de preço e reajuste em lote (1.20)
                $this->context->can(Permission::TabsManage) ? 'staff_consumption' : null, // consumo da equipe (1.15)
                $this->stockAllowed($unit) ? 'stock' : null,
                // 1.34: receber mercadoria já lançando a conta da compra no financeiro
                $this->stockAllowed($unit) && $this->context->can(Permission::FinanceManage) ? 'receive_with_bill' : null,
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

    /** 1.34: receber mercadoria de uma nota de compra, com a conta a pagar opcional. */
    public function receive(Request $request, ReceiveGoods $receive): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'supplier_id' => ['sometimes', 'nullable', 'uuid'],
            'invoice_number' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9.\/-]+$/'],
            'issued_on' => ['required', 'date_format:Y-m-d'],
            'items' => ['required', 'array', 'min:1', 'max:'.ReceiveGoods::MAX_ITEMS],
            'items.*.product_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'integer', 'between:1,9999'],
            'items.*.total_cost_cents' => ['sometimes', 'nullable', 'integer', 'between:0,10000000'],
            'bill' => ['sometimes', 'nullable', 'array'],
            'bill.amount_cents' => ['required_with:bill', 'integer', 'between:1,100000000'],
            'bill.paid_now' => ['required_with:bill', 'boolean'],
            'bill.due_on' => ['exclude_if:bill.paid_now,true', 'required_with:bill', 'date_format:Y-m-d'],
            'bill.method' => ['exclude_unless:bill.paid_now,true', 'required', Rule::in(array_keys(Bill::METHODS))],
        ], [], ['issued_on' => 'data da nota', 'invoice_number' => 'número da nota', 'items' => 'produtos', 'items.*.quantity' => 'quantidade',
            'items.*.total_cost_cents' => 'valor pago', 'bill.amount_cents' => 'valor da conta', 'bill.due_on' => 'vencimento', 'bill.method' => 'forma de pagamento']);
        $unit = $this->unitOr404((string) $data['unit_id']);
        $bill = isset($data['bill']) ? [
            'amount_cents' => (int) $data['bill']['amount_cents'], 'paid_now' => (bool) $data['bill']['paid_now'],
            'due_on' => isset($data['bill']['due_on']) ? (string) $data['bill']['due_on'] : '', 'method' => isset($data['bill']['method']) ? (string) $data['bill']['method'] : null,
        ] : null;
        $result = $receive->handle($unit, array_values(array_map(fn (array $i) => [
            'product_id' => (string) $i['product_id'], 'quantity' => (int) $i['quantity'],
            'total_cost_cents' => isset($i['total_cost_cents']) ? (int) $i['total_cost_cents'] : null,
        ], $data['items'])), [
            'supplier_id' => isset($data['supplier_id']) ? (string) $data['supplier_id'] : null,
            'invoice_number' => isset($data['invoice_number']) ? (string) $data['invoice_number'] : null,
            'issued_on' => (string) $data['issued_on'],
        ], $bill, $request->user());

        return response()->json(['data' => [
            'entries' => $result['entries'], 'units' => $result['units'], 'total_label' => Money::format($result['total_cents']),
            'bill' => $result['bill'] === null ? null : ['id' => $result['bill']->id, 'status' => $result['bill']->status, 'amount_label' => Money::format($result['bill']->amount_cents)],
            'message' => "{$result['units']} unidade(s) de {$result['entries']} produto(s) entraram no estoque.".($result['bill'] === null ? ''
                : ($result['bill']->status === Bill::PAID ? ' A compra ficou registrada como paga.' : ' A conta da compra está em Financeiro → Contas → A pagar.')),
        ]], 201);
    }

    public function stock(Request $request, string $product, ManageStock $stock): JsonResponse
    {
        $model = $this->find($product);
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'kind' => ['required', Rule::in(['entry', 'count', 'loss'])],
            // R1: entrada em unidades OU em embalagens.
            'quantity' => ['required_without:package_count', 'prohibits:package_count', 'integer', $request->input('kind') === 'count' ? 'between:0,99999' : 'between:1,9999'],
            'package_count' => ['sometimes', 'integer', 'between:1,999', Rule::prohibitedIf($request->input('kind') !== 'entry'), 'required_with:package_units'],
            'package_units' => ['sometimes', 'integer', 'between:1,10000', 'required_with:package_count'],
            'package_cost_cents' => ['sometimes', 'nullable', 'integer', 'between:0,1000000', 'prohibits:unit_cost_cents'],
            'package_label' => ['sometimes', 'nullable', 'string', 'min:2', 'max:30'],
            'unit_cost_cents' => ['sometimes', 'nullable', 'integer', 'between:0,1000000', Rule::prohibitedIf($request->input('kind') !== 'entry')],
            // Reposição pelo valor total pago pelas unidades que entram (R1).
            'total_cost_cents' => ['sometimes', 'nullable', 'integer', 'between:0,10000000', 'prohibits:unit_cost_cents,package_count', Rule::prohibitedIf($request->input('kind') !== 'entry')],
            'reason' => [$request->input('kind') === 'entry' ? 'nullable' : 'required', 'string', 'min:3', 'max:200'],
        ], [], ['quantity' => 'quantidade', 'reason' => 'motivo', 'unit_cost_cents' => 'custo', 'package_count' => 'embalagens',
            'package_units' => 'unidades por embalagem', 'package_cost_cents' => 'custo da embalagem', 'total_cost_cents' => 'valor total', 'package_label' => 'nome da embalagem']);
        if (! $this->context->can(Permission::ProductsManage)) {
            unset($data['package_cost_cents'], $data['total_cost_cents']); // custo só para quem vê custo (como na 1.10)
        }
        $unit = $this->unitOr404((string) $data['unit_id']);
        $quantity = (int) ($data['quantity'] ?? 0);
        $package = isset($data['package_count']) ? [
            'count' => (int) $data['package_count'], 'units' => (int) $data['package_units'],
            'cost_cents' => isset($data['package_cost_cents']) ? (int) $data['package_cost_cents'] : null,
            'label' => isset($data['package_label']) ? trim((string) $data['package_label']) : null,
        ] : null;
        if (isset($data['total_cost_cents']) && isset($data['quantity'])) {
            $package = ['count' => 1, 'units' => (int) $data['quantity'], 'cost_cents' => (int) $data['total_cost_cents'], 'label' => null, 'remember' => false];
        }
        $reason = isset($data['reason']) ? trim((string) $data['reason']) : null;
        match ($data['kind']) {
            'entry' => $stock->entry($model, $unit, $quantity, isset($data['unit_cost_cents']) ? (int) $data['unit_cost_cents'] : null, $reason ?: null, $package),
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

    /** Categorias da barbearia (1.20b, C1–C3). */
    public function categories(): JsonResponse
    {
        $this->authorizePermission(Permission::ProductsView);

        return response()->json(['data' => $this->categoryRows(true)]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::ProductsManage);
        $name = $this->categoryName($request);
        $category = DB::transaction(function () use ($name) {
            // uma criação de cada vez: trava a linha da barbearia no banco dela (a cópia, com banco por barbearia)
            DB::table('organizations')->where('id', $this->context->organizationId())->lockForUpdate()->first();
            if (ProductCategory::query()->count() >= ProductCategory::MAX) {
                throw new BusinessRuleException('too_many_categories', 'Limite de '.ProductCategory::MAX.' categorias.', 422);
            }
            $this->assertCategoryFree($name, null);
            $c = ProductCategory::query()->create(['name' => $name, 'position' => (int) ProductCategory::query()->max('position') + 1]);
            app(AuditLogger::class)->record('product_category.created', $c, null, ['name' => $name]);

            return $c;
        });

        return response()->json(['data' => ['id' => $category->id, 'name' => $category->name]], 201);
    }

    public function updateCategory(Request $request, string $category): JsonResponse
    {
        $this->authorizePermission(Permission::ProductsManage);
        $model = ProductCategory::query()->find($category) ?? throw new NotFoundHttpException;
        $data = $request->validate(['name' => ['sometimes', 'string', 'min:2', 'max:40'], 'status' => ['sometimes', Rule::in([ProductCategory::ACTIVE, ProductCategory::INACTIVE])]],
            [], ['name' => 'nome']);
        DB::transaction(function () use ($model, $data) {
            $before = ['name' => $model->name, 'status' => $model->status];
            if (isset($data['name'])) {
                $data['name'] = trim((string) preg_replace('/\s+/', ' ', (string) $data['name']));
                $this->assertCategoryFree($data['name'], $model->id);
            }
            $model->fill($data)->save();
            $after = ['name' => $model->name, 'status' => $model->status];
            $old = array_diff_assoc($before, $after);
            if ($old !== []) {
                app(AuditLogger::class)->record('product_category.updated', $model, $old, array_intersect_key($after, $old));
            }
        });

        return response()->json(['data' => $this->categoryRows(true)]);
    }

    private function categoryName(Request $request): string
    {
        $name = $request->validate(['name' => ['required', 'string', 'min:2', 'max:40']], [], ['name' => 'nome'])['name'];

        return trim((string) preg_replace('/\s+/', ' ', (string) $name));
    }

    private function assertCategoryFree(string $name, ?string $except): void
    {
        $taken = ProductCategory::query()->whereRaw('lower(name) = lower(?)', [$name])->when($except, fn ($q) => $q->whereKeyNot($except))->exists();
        if ($taken) {
            throw new BusinessRuleException('category_taken', 'Já existe uma categoria com esse nome.', 409, ['name' => ['Nome já usado.']]);
        }
    }

    /** @return list<array<string, mixed>> */
    private function categoryRows(bool $withInactive): array
    {
        $counts = Product::query()->where('status', Product::ACTIVE)->whereNotNull('category_id')->groupBy('category_id')->selectRaw('category_id, count(*) as total')->pluck('total', 'category_id');

        return array_values(ProductCategory::query()->when(! $withInactive, fn ($q) => $q->where('status', ProductCategory::ACTIVE))
            ->orderBy('position')->orderBy('name')->get()
            ->map(fn (ProductCategory $c) => ['id' => $c->id, 'name' => $c->name, 'status' => $c->status, 'products' => (int) ($counts[$c->id] ?? 0)])->all());
    }

    /** Regras de preço da barbearia (R9) e opções. */
    public function pricing(): JsonResponse
    {
        $this->authorizePermission(Permission::ProductsManage);

        return response()->json(['data' => $this->pricingData()]);
    }

    public function updatePricing(Request $request, UpdatePricingPolicy $update): JsonResponse
    {
        $this->authorizePermission(Permission::ProductsManage);
        /** @var array{default_markup_percent?: int, rounding?: string, staff_rule?: string, staff_markup_percent?: int} $data */
        $data = $request->validate([
            'default_markup_percent' => ['sometimes', 'integer', 'between:0,1000'],
            'rounding' => ['sometimes', Rule::in(array_keys(Pricing::ROUNDINGS))],
            'staff_rule' => ['sometimes', Rule::in(array_keys(Pricing::STAFF_RULES))],
            'staff_markup_percent' => ['sometimes', 'integer', 'between:0,1000'],
        ], [], ['default_markup_percent' => 'margem padrão', 'staff_markup_percent' => 'margem mínima']);
        $update($this->context->organization(), $data);

        return response()->json(['data' => $this->pricingData()]);
    }

    /** R8: sugestão e margem para o formulário, calculadas aqui. */
    public function suggestion(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::ProductsManage);
        $data = $request->validate([
            'cost_cents' => ['nullable', 'integer', 'between:0,1000000'],
            'price_cents' => ['nullable', 'integer', 'between:0,1000000'],
            'markup_percent' => ['nullable', 'integer', 'between:0,1000'],
        ]);
        $policy = Pricing::policy($this->context->organization());
        $markup = isset($data['markup_percent']) ? (int) $data['markup_percent'] : $policy['default_markup_percent'];
        $cost = isset($data['cost_cents']) ? (int) $data['cost_cents'] : null;
        $suggested = $cost === null ? null : Pricing::fromCost($cost, $markup, $policy['rounding']);
        $price = isset($data['price_cents']) ? (int) $data['price_cents'] : null;

        return response()->json(['data' => [
            'markup_percent' => $markup,
            'suggested_cents' => $suggested, 'suggested_label' => $suggested === null ? null : Money::format($suggested),
            'suggested_margin' => Pricing::margins($suggested, $cost),
            'price_margin' => Pricing::margins($price, $cost),
            'below_cost' => $price !== null && $cost !== null && $price < $cost,
        ]]);
    }

    public function repricePreview(Request $request, RepriceProducts $reprice): JsonResponse
    {
        $this->authorizePermission(Permission::ProductsManage);

        return response()->json(['data' => $reprice->preview($this->repriceRule($request)) + ['rule_label' => RepriceProducts::describe($this->repriceRule($request))]]);
    }

    public function reprice(Request $request, RepriceProducts $reprice): JsonResponse
    {
        $this->authorizePermission(Permission::ProductsManage);
        $id = $request->validate(['preview_id' => ['required', 'string', 'size:64']])['preview_id'];
        $count = $reprice->apply($this->repriceRule($request), (string) $id);

        return response()->json(['data' => ['count' => $count, 'message' => $count === 1 ? '1 preço reajustado.' : "{$count} preços reajustados."]]);
    }

    /** @return array{scope: string, mode: string, percent?: int|null, markup?: string|null, rounding: string} */
    private function repriceRule(Request $request): array
    {
        /** @var array{scope: string, mode: string, percent?: int|null, markup?: string|null, rounding: string} */
        return $request->validate([
            'scope' => ['required', Rule::in(['all', 'markup', 'fixed'])],
            'mode' => ['required', Rule::in(['markup', 'percent'])],
            'percent' => ['required_if:mode,percent', 'nullable', 'integer', 'between:-50,200'],
            'markup' => ['sometimes', 'nullable', Rule::in(['own', 'default'])],
            'rounding' => ['required', Rule::in(array_keys(Pricing::ROUNDINGS))],
        ], [], ['percent' => 'percentual', 'rounding' => 'arredondamento']);
    }

    /** @return array<string, mixed> */
    private function pricingData(): array
    {
        $policy = Pricing::policy($this->context->organization());
        $opts = fn (array $labels) => array_map(fn ($k, $v) => ['value' => $k, 'label' => $v], array_keys($labels), array_values($labels));

        return $policy + [
            'example' => 'Custo R$ 10,00 com '.$policy['default_markup_percent'].'% → '.Money::format((int) Pricing::fromCost(1000, $policy['default_markup_percent'], $policy['rounding'])),
            'options' => ['rounding' => $opts(Pricing::ROUNDING_LABELS), 'staff_rule' => $opts(Pricing::STAFF_RULES)],
        ];
    }

    /**
     * Histórico de custo (R5): últimas entradas com custo, da barbearia toda, com a variação.
     *
     * @return list<array<string, mixed>>
     */
    private function costHistory(Product $product, string $tz): array
    {
        $rows = StockMovement::query()->with('unit')->where('product_id', $product->id)->where('kind', StockMovement::ENTRY)
            ->whereNotNull('unit_cost_cents')->orderByDesc('created_at')->orderByDesc('id')->limit(25)->get()->values();
        $out = [];
        foreach ($rows->take(24) as $i => $m) {
            $prev = $rows->get($i + 1);
            $out[] = [
                'id' => $m->id, 'date' => CarbonImmutable::instance($m->created_at)->setTimezone($tz)->format('d/m/Y'),
                'unit_cost_label' => Money::format((int) $m->unit_cost_cents),
                'package_label' => self::packageLabel($m, true),
                'variation_label' => $prev === null || ! $prev->unit_cost_cents ? null : ManageStock::variation((int) $prev->unit_cost_cents, (int) $m->unit_cost_cents),
                'direction' => $prev === null ? null : ($m->unit_cost_cents <=> $prev->unit_cost_cents),
                'unit' => $m->unit?->name,
            ];
        }

        return $out;
    }

    /** "2 × 100 un. a R$ 18,90" (embalagens) ou "12 un. por R$ 199,90" (valor total). */
    private static function packageLabel(StockMovement $m, bool $withCost): ?string
    {
        if ($m->package_count === null) {
            return null;
        }
        $cost = $withCost && $m->package_cost_cents !== null ? Money::format($m->package_cost_cents) : null;

        return $m->cost_mode === 'total'
            ? "{$m->package_units} un.".($cost === null ? '' : " por {$cost}")
            : "{$m->package_count} × {$m->package_units} un.".($cost === null ? '' : " a {$cost}");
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
            ->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get();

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
                'package_label' => self::packageLabel($m, false),
                'by' => $m->author?->name, 'time' => CarbonImmutable::instance($m->created_at)->setTimezone($tz)->format('d/m H:i'),
            ])->all()),
            'allowed_actions' => array_values(array_filter([
                $withCost ? 'edit' : null, $this->stockAllowed($unit) ? 'stock' : null,
            ])),
        ] + ($withCost ? [
            'cost_history' => $this->costHistory($product, $tz),
            // 1.20b (P1–P2): previsão e conferência por profissional, só para a gerência.
            'forecast' => RestockForecast::forUnit($product, $unit, (int) $current?->quantity, (int) $current?->min_quantity),
            'withdrawals' => RestockForecast::byProfessional($product, $unit),
        ] : []);
    }

    /** @return array{name?: string, barcode?: string|null, price_cents?: int|null, cost_cents?: int|null, staff_price_cents?: int|null, status?: string, usage?: string, pricing?: string, markup_percent?: int|null, package_units?: int|null, package_label?: string|null, category_id?: string|null, staff_withdrawal?: string} */
    private function validated(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        /** @var array{name?: string, barcode?: string|null, price_cents?: int|null, cost_cents?: int|null, staff_price_cents?: int|null, status?: string, usage?: string, pricing?: string, markup_percent?: int|null, package_units?: int|null, package_label?: string|null, category_id?: string|null, staff_withdrawal?: string} */
        return $request->validate([
            'name' => [$required, 'string', 'min:2', 'max:80'],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:64'],
            'usage' => ['sometimes', Rule::in([Product::SALE, Product::SUPPLY, Product::BOTH])],
            'price_cents' => [$creating ? 'required_unless:usage,supply' : 'sometimes', 'nullable', 'integer', 'between:1,1000000'],
            'cost_cents' => ['sometimes', 'nullable', 'integer', 'between:0,1000000'],
            'staff_price_cents' => ['sometimes', 'nullable', 'integer', 'between:0,1000000'],
            'pricing' => ['sometimes', Rule::in([Product::FIXED, Product::MARKUP])],
            'markup_percent' => ['sometimes', 'nullable', 'integer', 'between:0,1000'],
            'package_units' => ['sometimes', 'nullable', 'integer', 'between:1,10000'],
            'package_label' => ['sometimes', 'nullable', 'string', 'min:2', 'max:30'],
            'status' => ['sometimes', Rule::in([Product::ACTIVE, Product::INACTIVE])],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
            'staff_withdrawal' => ['sometimes', Rule::in([Product::CHARGED, Product::FREE])],
        ], [], ['name' => 'nome', 'barcode' => 'código', 'price_cents' => 'preço', 'cost_cents' => 'custo', 'staff_price_cents' => 'preço para a equipe', 'usage' => 'uso', 'markup_percent' => 'margem', 'package_units' => 'unidades por embalagem', 'package_label' => 'nome da embalagem']);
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
