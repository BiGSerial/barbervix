<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Stations\SaveStation;
use App\Domain\Access\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\StationRequest;
use App\Http\Resources\StationResource;
use App\Models\Station;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class StationController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function index(string $unit): AnonymousResourceCollection
    {
        $this->authorizePermission(Permission::UnitsView);
        $model = $this->unit($unit);

        return StationResource::collection(Station::query()->where('unit_id', $model->id)->orderBy('name')->get())
            ->additional(['meta' => ['allowed_actions' => $this->context->can(Permission::UnitsManage) ? ['create'] : []]]);
    }

    public function store(StationRequest $request, string $unit, SaveStation $save): JsonResponse
    {
        /** @var array{name: string, sector?: string|null} $data */
        $data = $request->validated();

        return (new StationResource($save($this->unit($unit), null, $data)))->response()->setStatusCode(201);
    }

    public function update(StationRequest $request, string $unit, string $station, SaveStation $save): StationResource
    {
        $model = $this->unit($unit);
        $target = Station::query()->where('unit_id', $model->id)->find($station) ?? throw new NotFoundHttpException;
        /** @var array{name?: string, sector?: string|null, status?: string} $data */
        $data = $request->validated();

        return new StationResource($save($model, $target, $data));
    }

    private function unit(string $id): Unit
    {
        return $this->context->accessibleUnit($id) ?? throw new NotFoundHttpException;
    }
}
