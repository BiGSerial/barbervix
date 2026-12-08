<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Professionals\SaveProfessional;
use App\Actions\Schedules\HoursView;
use App\Actions\Schedules\SaveWorkWeek;
use App\Domain\Access\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\ProfessionalRequest;
use App\Http\Requests\WeekRequest;
use App\Http\Resources\ProfessionalResource;
use App\Models\Membership;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ProfessionalController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly SaveProfessional $save,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorizePermission(Permission::ProfessionalsView);
        $filters = $request->validate(['status' => ['nullable', 'in:active,inactive'], 'unit_id' => ['nullable', 'uuid']]);
        $accessible = $this->context->accessibleUnitIds();

        $professionals = Professional::query()->with(['units', 'services', 'membership.user'])
            ->when($accessible !== null, fn ($q) => $q->whereHas('units', fn ($u) => $u->whereIn('units.id', $accessible ?? [])))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['unit_id'] ?? null, fn ($q, $v) => $q->whereHas('units', fn ($u) => $u->where('units.id', $v)))
            ->orderBy('display_name')->get();

        $meta = ['allowed_actions' => $this->context->can(Permission::ProfessionalsManage) ? ['create'] : []];
        if ($this->context->can(Permission::ProfessionalsManage)) {
            $meta['form_options'] = $this->formOptions();
        }

        return ProfessionalResource::collection($professionals)->additional(['meta' => $meta]);
    }

    public function show(string $professional): ProfessionalResource
    {
        $this->authorizePermission(Permission::ProfessionalsView);

        return new ProfessionalResource($this->find($professional)->load(['units', 'services', 'membership.user']));
    }

    public function store(ProfessionalRequest $request): JsonResponse
    {
        return (new ProfessionalResource(($this->save)(null, $request->validated())))->response()->setStatusCode(201);
    }

    public function update(ProfessionalRequest $request, string $professional): ProfessionalResource
    {
        return new ProfessionalResource(($this->save)($this->find($professional), $request->validated()));
    }

    public function schedule(Request $request, string $professional): JsonResponse
    {
        $this->authorizePermission(Permission::ProfessionalsView);
        $model = $this->find($professional);
        $unit = $this->unitFrom($request->validate(['unit_id' => ['required', 'uuid']])['unit_id']);

        return response()->json(['data' => [
            'unit' => ['id' => $unit->id, 'name' => $unit->name],
            'days' => HoursView::forProfessional($model, $unit),
            'unit_hours' => HoursView::forUnit($unit),
            'allowed_actions' => $this->context->can(Permission::SchedulesManage) ? ['update'] : [],
        ]]);
    }

    public function updateSchedule(WeekRequest $request, string $professional, SaveWorkWeek $save): JsonResponse
    {
        $model = $this->find($professional);
        $unit = $this->unitFrom((string) $request->validated('unit_id'));
        /** @var list<array{weekday: int, work: list<array{start: string, end: string}>, breaks: list<array{start: string, end: string}>}> $days */
        $days = $request->days(['work', 'breaks']);
        $save($model, $unit, $days);

        return $this->schedule($request, $professional);
    }

    private function find(string $id): Professional
    {
        $professional = Professional::query()->find($id);
        if (! $professional || ! $this->save->canManage($professional)) {
            throw new NotFoundHttpException;
        }

        return $professional;
    }

    private function unitFrom(string $id): Unit
    {
        return $this->context->accessibleUnit($id) ?? throw new NotFoundHttpException;
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        $accessible = $this->context->accessibleUnitIds();
        $linked = Professional::query()->whereNotNull('membership_id')->pluck('membership_id')->all();

        return [
            'units' => Unit::query()->where('status', Unit::STATUS_ACTIVE)
                ->when($accessible !== null, fn ($q) => $q->whereIn('id', $accessible ?? []))
                ->orderBy('name')->get()->map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'services' => Service::query()->where('status', Service::STATUS_ACTIVE)->orderBy('name')->get()
                ->map(fn (Service $s) => ['id' => $s->id, 'name' => $s->name, 'duration_min' => $s->duration_min])->values(),
            // Pessoas da equipe com acesso ativo ainda sem vínculo (para o profissional usar o app).
            'members' => Membership::query()->with('user')->where('status', Membership::STATUS_ACTIVE)
                ->whereNotIn('id', $linked)->get()
                ->map(fn (Membership $m) => ['id' => $m->id, 'name' => $m->user->name])->sortBy('name')->values(),
        ];
    }
}
