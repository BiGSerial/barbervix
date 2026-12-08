<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Units\SaveUnit;
use App\Domain\Access\Permission;
use App\Domain\Units\UnitOptions;
use App\Http\Controllers\Controller;
use App\Http\Requests\UnitRequest;
use App\Http\Resources\UnitResource;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class UnitController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function index(): AnonymousResourceCollection
    {
        $this->authorizePermission(Permission::UnitsView);
        $membership = $this->context->membership();

        $units = Unit::query()
            ->when(! $membership->all_units, fn ($q) => $q->whereIn('id', $membership->units->pluck('id')))
            ->orderBy('name')
            ->get();

        return UnitResource::collection($units)->additional(['meta' => [
            'allowed_actions' => $this->canCreate() ? ['create'] : [],
            'form_options' => UnitOptions::forForm(),
        ]]);
    }

    public function show(string $unit): UnitResource
    {
        $this->authorizePermission(Permission::UnitsView);

        return new UnitResource($this->findAccessible($unit));
    }

    public function store(UnitRequest $request, SaveUnit $save): JsonResponse
    {
        if (! $this->canCreate()) {
            throw new AuthorizationException;
        }

        return (new UnitResource($save(null, $request->validated())))->response()->setStatusCode(201);
    }

    public function update(UnitRequest $request, string $unit, SaveUnit $save): UnitResource
    {
        $this->authorizePermission(Permission::UnitsManage);

        return new UnitResource($save($this->findAccessible($unit), $request->validated()));
    }

    /**
     * Criar unidade exige gerenciar unidades e acesso a todas elas (uma unidade nova
     * fica fora do escopo de quem tem acesso restrito), salvo quem gerencia a organização.
     */
    private function canCreate(): bool
    {
        return $this->context->can(Permission::UnitsManage)
            && ($this->context->membership()->all_units || $this->context->can(Permission::OrganizationManage));
    }

    private function findAccessible(string $id): Unit
    {
        $unit = Unit::query()->find($id);

        if (! $unit || ! $this->context->canAccessUnit($unit)) {
            throw new NotFoundHttpException;
        }

        return $unit;
    }
}
