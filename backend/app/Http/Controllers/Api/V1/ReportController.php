<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
use App\Domain\Reports\AttendanceReport;
use App\Domain\Reports\Overview;
use App\Domain\Reports\ServiceMargins;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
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

    /** Relatório de atendimento (1.26): espera, duração, meta e evolução por dia. */
    public function attendance(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::ReportsView);
        $data = $request->validate(['unit_id' => ['nullable', 'uuid'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);
        $units = $this->units();
        if ($units === []) {
            throw new NotFoundHttpException;
        }
        $unit = isset($data['unit_id']) ? ($this->context->accessibleUnit($data['unit_id']) ?? throw new NotFoundHttpException) : Unit::query()->findOrFail($units[0]['id']);
        $today = CarbonImmutable::now($unit->timezone);
        $from = CarbonImmutable::parse($data['from'] ?? $today->startOfMonth()->toDateString(), $unit->timezone)->startOfDay();
        $to = CarbonImmutable::parse($data['to'] ?? $today->toDateString(), $unit->timezone)->startOfDay();
        if ($to->lessThan($from) || $from->diffInDays($to) + 1 > AttendanceReport::MAX_DAYS) {
            throw new BusinessRuleException('invalid_period', 'Escolha um período de até '.AttendanceReport::MAX_DAYS.' dias, com o fim depois do início.', 422, ['to' => ['Período inválido.']]);
        }

        return response()->json([
            'data' => AttendanceReport::run($unit, $from->toDateString(), $to->toDateString()),
            'meta' => ['units' => $units, 'unit_id' => $unit->id, 'from' => $from->toDateString(), 'to' => $to->toDateString(),
                'can_set_target' => $this->context->can(Permission::UnitsManage)],
        ]);
    }

    /** Visão geral com gráficos (1.36): faturamento, atendimentos, profissionais, serviços e horários. */
    public function overview(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::ReportsView);
        $data = $request->validate(['unit_id' => ['nullable', 'uuid'], 'days' => ['nullable', 'integer', Rule::in(Overview::PERIODS)]], [], ['days' => 'período']);
        $units = $this->units();
        if ($units === []) {
            throw new NotFoundHttpException;
        }
        $unit = isset($data['unit_id']) ? ($this->context->accessibleUnit($data['unit_id']) ?? throw new NotFoundHttpException) : Unit::query()->findOrFail($units[0]['id']);

        return response()->json([
            'data' => Overview::run($unit, (int) ($data['days'] ?? 30)),
            'meta' => ['units' => $units, 'unit_id' => $unit->id, 'periods' => Overview::PERIODS],
        ]);
    }

    /** Meta de espera da unidade (1.26), em minutos. */
    public function waitTarget(Request $request, AuditLogger $audit): JsonResponse
    {
        $this->authorizePermission(Permission::UnitsManage);
        $data = $request->validate(['unit_id' => ['required', 'uuid'], 'minutes' => ['required', 'integer', 'between:1,240']], [], ['minutes' => 'meta']);
        $unit = $this->context->accessibleUnit($data['unit_id']) ?? throw new NotFoundHttpException;
        DB::transaction(function () use ($unit, $data, $audit) {
            $before = $unit->wait_target_minutes;
            $unit->forceFill(['wait_target_minutes' => (int) $data['minutes']])->save();
            $audit->record('unit.wait_target', $unit, ['minutes' => $before], ['minutes' => $unit->wait_target_minutes], $unit->id);
        });

        return response()->json(['data' => ['unit_id' => $unit->id, 'minutes' => $unit->wait_target_minutes]]);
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
