<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Commission\ManageAdjustment;
use App\Domain\Access\Permission;
use App\Domain\Agenda\AgendaAccess;
use App\Http\Controllers\Controller;
use App\Models\CommissionPayout;
use App\Models\ProfessionalAdjustment;
use App\Models\ProfessionalConsumption;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Vales/adiantamentos e bônus registrados na conta do profissional (1.15, K17–K21). */
class AdjustmentController extends Controller
{
    public function __construct(private readonly TenantContext $context, private readonly AgendaAccess $agenda) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['sometimes', 'nullable', 'uuid'], 'professional_id' => ['sometimes', 'nullable', 'uuid'],
            'from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $unit = empty($data['unit_id']) ? null : $this->unit((string) $data['unit_id']);
        $unitIds = $unit ? [$unit->id] : ($this->context->accessibleUnitIds() ?? Unit::query()->pluck('id')->all()); // null = todas
        $tz = $unit !== null ? $unit->timezone : (Unit::query()->whereIn('id', $unitIds)->value('timezone') ?? 'America/Sao_Paulo');
        $all = $this->context->can(Permission::CommissionsView);
        $own = $this->agenda->ownProfessionalId();
        if (! $all && $own === null) {
            throw new AuthorizationException;
        }
        $today = CarbonImmutable::now()->setTimezone($tz);
        $from = $data['from'] ?? $today->startOfMonth()->toDateString();
        $to = $data['to'] ?? $today->toDateString();
        $rows = ProfessionalAdjustment::query()->with(['professional', 'author', 'unit'])->whereIn('unit_id', $unitIds)
            ->whereBetween('occurred_on', [$from, $to])
            ->when(! $all, fn ($q) => $q->where('professional_id', $own))
            ->when($all && ! empty($data['professional_id']), fn ($q) => $q->where('professional_id', $data['professional_id']))
            ->orderByDesc('occurred_on')->orderByDesc('created_at')->limit(300)->get();

        return response()->json([
            'data' => $rows->map(fn (ProfessionalAdjustment $a) => $this->row($a, $a->unit))->values(),
            'meta' => ['from' => $from, 'to' => $to, 'can_manage' => $unit !== null && $this->canManage($unit), 'max_days_back' => ManageAdjustment::MAX_DAYS_BACK],
        ]);
    }

    public function store(Request $request, ManageAdjustment $manage): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'], 'professional_id' => ['required', 'uuid'],
            'kind' => ['required', Rule::in([ProfessionalAdjustment::ADVANCE, ProfessionalAdjustment::BONUS])],
            'amount_cents' => ['required', 'integer', 'between:1,10000000'],
            'method' => ['required_if:kind,advance', 'prohibited_if:kind,bonus', 'nullable', Rule::in(array_keys(CommissionPayout::METHODS))],
            'description' => ['required', 'string', 'min:3', 'max:120'],
            'occurred_on' => ['required', 'date_format:Y-m-d'],
        ], [], ['amount_cents' => 'valor', 'method' => 'forma', 'description' => 'descrição', 'occurred_on' => 'data']);
        $unit = $this->unit((string) $data['unit_id']);
        if (! $this->canManage($unit)) {
            throw new AuthorizationException;
        }
        $adjustment = $manage->create($unit, $data, $this->user($request));

        return response()->json(['data' => $this->row($adjustment->load(['professional', 'author']), $unit)], 201);
    }

    public function cancel(Request $request, string $adjustment, ManageAdjustment $manage): JsonResponse
    {
        $model = ProfessionalAdjustment::query()->whereKey($adjustment)->first() ?? throw new NotFoundHttpException;
        $unit = $this->unit($model->unit_id);
        if (! $this->canManage($unit)) {
            throw new AuthorizationException;
        }
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);
        $done = $manage->cancel($model, trim((string) $data['reason']), $this->user($request));

        return response()->json(['data' => $this->row($done->load(['professional', 'author']), $unit)]);
    }

    /** @return array<string, mixed> */
    private function row(ProfessionalAdjustment $a, Unit $unit): array
    {
        return [
            'id' => $a->id, 'professional' => ['id' => $a->professional_id, 'name' => $a->professional->display_name],
            'kind' => $a->kind, 'kind_label' => $a->kindLabel(), 'amount_cents' => $a->amount_cents,
            'amount_label' => ($a->kind === ProfessionalAdjustment::BONUS ? '+ ' : '− ').Money::format($a->amount_cents),
            'method_label' => $a->method ? CommissionPayout::METHODS[$a->method] : null,
            'description' => $a->description, 'date_label' => $a->occurred_on->format('d/m/Y'),
            'registered_label' => CarbonImmutable::instance($a->created_at)->setTimezone($unit->timezone)->format('d/m/Y H:i'),
            'by' => $a->author?->name,
            'status' => $a->status, 'status_label' => ProfessionalConsumption::statusLabel($a->status), 'cancel_reason' => $a->cancel_reason,
            'allowed_actions' => $a->status === ProfessionalConsumption::OPEN && $this->canManage($unit) ? ['cancel'] : [],
        ];
    }

    private function canManage(Unit $unit): bool
    {
        return $this->context->can(Permission::CommissionsManage) && $this->context->canAccessUnit($unit);
    }

    private function unit(string $id): Unit
    {
        $unit = Unit::query()->whereKey($id)->first();
        if ($unit === null || ! $this->context->canAccessUnit($unit)) {
            throw new NotFoundHttpException;
        }

        return $unit;
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthorizationException;
        }

        return $user;
    }
}
