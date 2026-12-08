<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Services\SaveService;
use App\Domain\Access\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\ServiceRequest;
use App\Http\Resources\ServiceResource;
use App\Models\Service;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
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
