<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permission;
use App\Domain\Reports\ServiceMargins;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Relatórios da gerência (1.16). */
final class ReportController extends Controller
{
    public const MAX_DAYS = 92;

    public function __construct(private readonly TenantContext $context) {}

    public function serviceMargins(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::ReportsView);
        $data = $request->validate([
            'unit_id' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $units = $this->units();
        if ($units === []) {
            throw new NotFoundHttpException;
        }
        $unit = isset($data['unit_id'])
            ? ($this->context->accessibleUnit($data['unit_id']) ?? throw new NotFoundHttpException)
            : Unit::query()->findOrFail($units[0]['id']);

        $today = CarbonImmutable::now($unit->timezone);
        $from = CarbonImmutable::parse($data['from'] ?? $today->startOfMonth()->toDateString(), $unit->timezone)->startOfDay();
        $to = CarbonImmutable::parse($data['to'] ?? $today->toDateString(), $unit->timezone)->startOfDay();
        if ($to->lessThan($from) || $from->diffInDays($to) + 1 > self::MAX_DAYS) {
            throw new BusinessRuleException('invalid_period', 'Escolha um período de até '.self::MAX_DAYS.' dias, com o fim depois do início.', 422,
                ['to' => ['Período inválido.']]);
        }

        return response()->json([
            'data' => ServiceMargins::run($unit, $from->toDateString(), $to->toDateString()),
            'meta' => ['units' => $units],
        ]);
    }

    /** @return list<array{id: string, name: string}> */
    private function units(): array
    {
        $accessible = $this->context->accessibleUnitIds();

        return array_values(Unit::query()->where('status', Unit::STATUS_ACTIVE)
            ->when($accessible !== null, fn ($q) => $q->whereIn('id', $accessible ?? []))
            ->orderBy('name')->get(['id', 'name'])
            ->map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name])->all());
    }
}
