<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\TimeBlocks\SaveTimeBlock;
use App\Domain\Access\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\TimeBlockRequest;
use App\Http\Resources\TimeBlockResource;
use App\Models\Professional;
use App\Models\TimeBlock;
use App\Models\Unit;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class TimeBlockController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly SaveTimeBlock $save,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorizePermission(Permission::ProfessionalsView);
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'unit_id' => ['nullable', 'uuid'],
            'professional_id' => ['nullable', 'uuid'],
        ]);
        $from = isset($filters['from']) ? CarbonImmutable::parse($filters['from']) : CarbonImmutable::now()->startOfDay()->subDay();
        $to = isset($filters['to']) ? CarbonImmutable::parse($filters['to']) : $from->addDays(90);
        $accessible = $this->context->accessibleUnitIds();

        $blocks = TimeBlock::query()->with(['unit', 'professional.units', 'station'])
            ->where('ends_at', '>', $from)->where('starts_at', '<', $to)
            ->when($accessible !== null, function ($q) use ($accessible) {
                $professionalIds = Professional::query()->whereHas('units', fn ($u) => $u->whereIn('units.id', $accessible ?? []))->pluck('id');
                $q->where(fn ($w) => $w->whereIn('unit_id', $accessible ?? [])
                    ->orWhere(fn ($p) => $p->whereNull('unit_id')->whereIn('professional_id', $professionalIds)));
            })
            ->when($filters['unit_id'] ?? null, fn ($q, $v) => $q->where('unit_id', $v))
            ->when($filters['professional_id'] ?? null, fn ($q, $v) => $q->where('professional_id', $v))
            ->orderBy('starts_at')->limit(500)->get();

        $kinds = [];
        foreach (TimeBlock::KINDS as $kind) {
            $permission = in_array($kind, TimeBlock::PERSONAL_KINDS, true) ? Permission::SchedulesManage : Permission::BlocksManage;
            if ($this->context->can($permission)) {
                $kinds[] = ['key' => $kind, 'label' => TimeBlock::label($kind), 'needs_professional' => in_array($kind, TimeBlock::PERSONAL_KINDS, true), 'unit_only' => $kind === 'holiday'];
            }
        }

        return TimeBlockResource::collection($blocks)->additional(['meta' => [
            'allowed_actions' => array_values(array_filter([
                $kinds === [] ? null : 'create',
                $this->context->can(Permission::SchedulesManage) ? 'decide_time_off' : null, // 1.19, H13
            ])),
            'kinds' => $kinds,
            'units' => Unit::query()->where('status', Unit::STATUS_ACTIVE)
                ->when($accessible !== null, fn ($q) => $q->whereIn('id', $accessible ?? []))
                ->orderBy('name')->get()->map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'professionals' => Professional::query()->with('units:id')->where('status', Professional::STATUS_ACTIVE)
                ->when($accessible !== null, fn ($q) => $q->whereHas('units', fn ($u) => $u->whereIn('units.id', $accessible ?? [])))
                ->orderBy('display_name')->get()
                ->map(fn (Professional $p) => ['id' => $p->id, 'name' => $p->display_name, 'unit_ids' => $p->units->pluck('id')])->values(),
        ]]);
    }

    public function store(TimeBlockRequest $request): JsonResponse
    {
        $data = $request->validated();
        $this->authorizeKind((string) $data['kind']);
        /** @var User $user */
        $user = $request->user();

        return (new TimeBlockResource($this->save->create($data, $user->id)))->response()->setStatusCode(201);
    }

    public function destroy(string $block): Response
    {
        $model = TimeBlock::query()->find($block);
        if (! $model || ! $this->save->inScope($model)) {
            throw new NotFoundHttpException;
        }
        $this->authorizeKind($model->kind);
        $this->save->delete($model);

        return response()->noContent();
    }

    private function authorizeKind(string $kind): void
    {
        $permission = in_array($kind, TimeBlock::PERSONAL_KINDS, true) ? Permission::SchedulesManage : Permission::BlocksManage;
        if (! $this->context->can($permission)) {
            throw new AuthorizationException('Você não tem permissão para este tipo de registro.');
        }
    }
}
