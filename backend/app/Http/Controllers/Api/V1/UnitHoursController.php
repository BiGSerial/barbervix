<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Schedules\HoursView;
use App\Actions\Schedules\SaveUnitHours;
use App\Domain\Access\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\WeekRequest;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class UnitHoursController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function show(string $unit): JsonResponse
    {
        $this->authorizePermission(Permission::UnitsView);

        return $this->respond($this->unit($unit));
    }

    public function update(WeekRequest $request, string $unit, SaveUnitHours $save): JsonResponse
    {
        $model = $this->unit($unit);
        /** @var list<array{weekday: int, intervals: list<array{start: string, end: string}>}> $days */
        $days = $request->days(['intervals']);
        $result = $save($model, $days);

        return $this->respond($model, $result['warnings']);
    }

    /** @param  list<string>  $warnings */
    private function respond(Unit $unit, array $warnings = []): JsonResponse
    {
        return response()->json([
            'data' => [
                'days' => HoursView::forUnit($unit),
                'allowed_actions' => $this->context->can(Permission::SchedulesManage) ? ['update'] : [],
            ],
            'meta' => ['warnings' => $warnings],
        ]);
    }

    private function unit(string $id): Unit
    {
        return $this->context->accessibleUnit($id) ?? throw new NotFoundHttpException;
    }
}
