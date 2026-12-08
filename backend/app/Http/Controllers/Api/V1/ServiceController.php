<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Services\SaveService;
use App\Actions\Services\SaveServiceSupplies;
use App\Domain\Access\Permission;
use App\Domain\Services\SupplyCost;
use App\Http\Controllers\Controller;
use App\Http\Requests\ServiceRequest;
use App\Http\Resources\ServiceResource;
use App\Models\Service;
use App\Models\ServiceSupply;
use App\Models\Unit;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ServiceController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorizePermission(Permission::ServicesView);
        $filters = $request->validate([
            'status' => ['nullable', 'in:active,inactive'],
            'unit_id' => ['nullable', 'uuid'],
            'q' => ['nullable', 'string', 'max:80'],
        ]);

        $services = Service::query()->with('units')
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['unit_id'] ?? null, fn ($q, $v) => $q->whereHas('units', fn ($u) => $u->where('units.id', $v)))
            ->when($filters['q'] ?? null, fn ($q, $v) => $q->where('name', 'ilike', '%'.addcslashes($v, '%_\\').'%'))
            ->orderBy('name')->get();

        return ServiceResource::collection($services)->additional(['meta' => [
            'allowed_actions' => $this->context->can(Permission::ServicesManage) ? ['create'] : [],
            'units' => $this->unitOptions(),
        ]]);
    }

    public function store(ServiceRequest $request, SaveService $save): JsonResponse
    {
        return (new ServiceResource($save(null, $request->validated())))->response()->setStatusCode(201);
    }

    public function update(ServiceRequest $request, string $service, SaveService $save): ServiceResource
    {
        $model = Service::query()->find($service) ?? throw new NotFoundHttpException;

        return new ServiceResource($save($model, $request->validated()));
    }

    /** Ficha técnica do serviço, com custo e margem para quem vê custo (1.16, F11–F12). */
    public function supplies(string $service): JsonResponse
    {
        $this->authorizePermission(Permission::ServicesView);
        $model = Service::query()->with('units')->find($service) ?? throw new NotFoundHttpException;

        return response()->json(['data' => $this->suppliesPayload($model)]);
    }

    public function saveSupplies(Request $request, string $service, SaveServiceSupplies $save): JsonResponse
    {
        $this->authorizePermission(Permission::ServicesManage);
        $model = Service::query()->find($service) ?? throw new NotFoundHttpException;
        $data = $request->validate([
            'items' => ['present', 'array', 'max:'.ServiceSupply::MAX_ITEMS],
            'items.*.product_id' => ['required', 'uuid', 'distinct'],
            'items.*.mode' => ['required', Rule::in([ServiceSupply::QUANTITY, ServiceSupply::YIELD])],
            'items.*.quantity' => ['required_if:items.*.mode,quantity', 'nullable', 'regex:/^\d{1,3}(\.\d{1,3})?$/'],
            'items.*.yield_count' => ['required_if:items.*.mode,yield', 'nullable', 'integer', 'between:1,10000'],
        ], [
            'items.*.quantity.regex' => 'Use até 3 casas decimais (ex.: 0,5 ou 0,025).',
            'items.*.product_id.distinct' => 'Produto repetido na ficha.',
        ], ['items.*.quantity' => 'quantidade', 'items.*.yield_count' => 'rendimento', 'items.*.product_id' => 'produto']);

        $rows = [];
        foreach ($data['items'] as $i => $item) {
            $milli = null;
            if ($item['mode'] === ServiceSupply::QUANTITY) {
                $milli = self::milli((string) $item['quantity']);
                if ($milli < 1 || $milli > 100_000) {
                    throw ValidationException::withMessages(["items.$i.quantity" => ['A quantidade vai de 0,001 a 100.']]);
                }
            }
            $rows[] = ['product_id' => (string) $item['product_id'], 'mode' => (string) $item['mode'], 'quantity_milli' => $milli,
                'yield_count' => $item['mode'] === ServiceSupply::YIELD ? (int) $item['yield_count'] : null];
        }
        $save($model, $rows);

        return response()->json(['data' => $this->suppliesPayload($model->load('units'))]);
    }

    /** "0.025" → 25 (milésimos), sem ponto flutuante (F2). */
    private static function milli(string $decimal): int
    {
        [$int, $frac] = array_pad(explode('.', $decimal, 2), 2, '');

        return (int) $int * 1000 + (int) str_pad($frac, 3, '0');
    }

    /** @return array<string, mixed> */
    private function suppliesPayload(Service $service): array
    {
        $withCost = $this->context->can(Permission::ProductsManage);
        $cost = SupplyCost::forService($service->id);
        $accessible = $this->context->accessibleUnitIds();
        $margins = [];
        if ($withCost) {
            foreach ($service->units as $unit) {
                if ($accessible !== null && ! in_array($unit->id, $accessible, true)) {
                    continue;
                }
                /** @var object{price_cents: int|null} $pivot */
                $pivot = $unit->getRelation('pivot');
                $price = $pivot->price_cents ?? $service->price_cents;
                $margin = $price - ($cost !== null ? $cost->totalCents : 0);
                $margins[] = [
                    'unit_id' => $unit->id, 'unit_name' => $unit->name,
                    'price_label' => Money::format($price), 'margin_cents' => $margin, 'margin_label' => Money::format($margin),
                    'margin_percent_label' => $price > 0 ? number_format($margin * 100 / $price, 1, ',', '.').'%' : null,
                ];
            }
        }

        return [
            'service_id' => $service->id,
            'has_supplies' => $cost !== null,
            'with_cost' => $withCost,
            'margins' => $margins,
            'allowed_actions' => $this->context->can(Permission::ServicesManage) ? ['update'] : [],
        ] + ($cost?->toArray($withCost) ?? ['items' => [], 'warnings' => []] + ($withCost ? ['total_cents' => 0, 'total_label' => Money::format(0), 'complete' => true] : []));
    }

    /** @return list<array{id: string, name: string}> */
    private function unitOptions(): array
    {
        $accessible = $this->context->accessibleUnitIds();

        return array_values(Unit::query()->where('status', Unit::STATUS_ACTIVE)
            ->when($accessible !== null, fn ($q) => $q->whereIn('id', $accessible ?? []))
            ->orderBy('name')->get(['id', 'name'])
            ->map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name])->all());
    }
}
