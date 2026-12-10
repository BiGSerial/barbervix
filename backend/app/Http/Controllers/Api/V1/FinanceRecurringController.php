<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Finance\ManageRecurring;
use App\Domain\Finance\FinanceAccess;
use App\Domain\Finance\FinanceCategory;
use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\RecurringEntry;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Gastos fixos e salário (financeiro F10, F11, F15). Regras em App\Actions\Finance\ManageRecurring. */
class FinanceRecurringController extends Controller
{
    public function __construct(private readonly FinanceAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate(['unit_id' => ['required', 'uuid'], 'direction' => ['sometimes', Rule::in(['in', 'out'])]]);
        $unit = $this->unit((string) $input['unit_id']);
        $direction = (string) ($input['direction'] ?? 'out');
        $rows = RecurringEntry::query()->with(['unit', 'membership.user'])->where('unit_id', $unit->id)->where('direction', $direction)
            ->orderByDesc('active')->orderBy('category')->orderBy('description')->get();
        $members = Membership::query()->with(['user', 'units'])->where('status', 'active')->get()
            ->filter(fn (Membership $m) => $m->canAccessUnit($unit))
            ->map(fn (Membership $m) => ['id' => $m->id, 'name' => $m->user->name])->sortBy('name')->values();

        return response()->json([
            'data' => $rows->map(fn (RecurringEntry $r) => $this->row($r))->values(),
            'meta' => [
                'can_manage' => $this->access->canManage($unit),
                'categories' => FinanceCategory::options($direction),
                'direction' => $direction,
                'members' => $this->access->canManage($unit) ? $members : [],
                'monthly_total_label' => Money::format((int) $rows->where('active', true)->sum('amount_cents')),
                'max_months_back' => ManageRecurring::MAX_MONTHS_BACK,
                'current_month' => CarbonImmutable::now()->setTimezone($unit->timezone)->format('Y-m'),
            ],
        ]);
    }

    public function store(Request $request, ManageRecurring $manage): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'category' => ['required', Rule::in(array_map(fn (FinanceCategory $c) => $c->value, FinanceCategory::cases()))], // direção vem da categoria (1.24: receita recorrente)
            'description' => ['required', 'string', 'min:2', 'max:80'],
            'amount_cents' => ['required', 'integer', 'between:1,100000000'],
            'due_day' => ['required', 'integer', 'between:1,28'],
            'starts_on' => ['required', 'date_format:Y-m'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m'],
            'membership_id' => ['sometimes', 'nullable', 'uuid'],
        ], [], $this->names());
        $unit = $this->unit((string) $data['unit_id']);
        $this->authorizeManage($unit);

        return response()->json(['data' => $this->row($manage->create($unit, $data, $this->user($request))->load(['unit', 'membership.user']))], 201);
    }

    public function update(Request $request, string $recurring, ManageRecurring $manage): JsonResponse
    {
        $model = RecurringEntry::query()->with('unit')->whereKey($recurring)->first();
        if ($model === null || ! $this->access->canView($model->unit)) {
            throw new NotFoundHttpException;
        }
        $this->authorizeManage($model->unit);
        $data = $request->validate([
            'description' => ['sometimes', 'string', 'min:2', 'max:80'],
            'amount_cents' => ['sometimes', 'integer', 'between:1,100000000'],
            'due_day' => ['sometimes', 'integer', 'between:1,28'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m'],
            'active' => ['sometimes', 'boolean'],
        ], [], $this->names());

        return response()->json(['data' => $this->row($manage->update($model, $data)->load(['unit', 'membership.user']))]);
    }

    /** @return array<string, mixed> */
    private function row(RecurringEntry $r): array
    {
        return [
            'id' => $r->id, 'category' => $r->category, 'category_label' => FinanceCategory::from($r->category)->label(),
            'description' => $r->description, 'person' => $r->membership?->user?->name,
            'amount_cents' => $r->amount_cents, 'amount_label' => Money::format($r->amount_cents),
            'due_day' => $r->due_day, 'starts_on' => $r->starts_on->format('Y-m'), 'starts_label' => $r->starts_on->format('m/Y'),
            'ends_on' => $r->ends_on?->format('Y-m'), 'ends_label' => $r->ends_on?->format('m/Y'),
            'active' => $r->active,
            'allowed_actions' => $this->access->canManage($r->unit) ? ['edit', $r->active ? 'deactivate' : 'activate'] : [],
        ];
    }

    /** @return array<string, string> */
    private function names(): array
    {
        return ['category' => 'categoria', 'description' => 'descrição', 'amount_cents' => 'valor', 'due_day' => 'dia do vencimento', 'starts_on' => 'primeiro mês', 'ends_on' => 'último mês', 'membership_id' => 'pessoa'];
    }

    private function unit(string $id): Unit
    {
        $unit = Unit::query()->whereKey($id)->first();
        if ($unit === null || ! $this->access->canView($unit)) {
            throw new NotFoundHttpException;
        }

        return $unit;
    }

    private function authorizeManage(Unit $unit): void
    {
        if (! $this->access->canManage($unit)) {
            throw new AuthorizationException;
        }
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new AuthorizationException;
    }
}
