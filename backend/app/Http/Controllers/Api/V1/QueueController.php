<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Queue\ManageQueue;
use App\Actions\Queue\SetDayStation;
use App\Domain\Queue\DayStation;
use App\Domain\Queue\QueueAccess;
use App\Domain\Queue\QueueBoard;
use App\Http\Controllers\Controller;
use App\Http\Resources\VisitResource;
use App\Models\Station;
use App\Models\Unit;
use App\Models\User;
use App\Models\Visit;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class QueueController extends Controller
{
    private const WITH = ['unit', 'appointment.items', 'appointment.client', 'client', 'preferredProfessional', 'professional', 'station'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly QueueAccess $access,
        private readonly ManageQueue $queue,
    ) {}

    public function show(Request $request, QueueBoard $board): JsonResponse
    {
        $data = $request->validate(['unit_id' => ['nullable', 'uuid']]);
        $units = $this->visibleUnits();
        if ($units === []) {
            throw new AuthorizationException('Você não tem acesso à fila.');
        }
        $unit = isset($data['unit_id']) ? (collect($units)->firstWhere('id', $data['unit_id']) ?? throw new NotFoundHttpException) : $units[0];

        return response()->json([
            'data' => $board->build($unit, $request),
            'meta' => ['units' => array_map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name], $units)],
        ]);
    }

    public function walkIn(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'client_id' => ['nullable', 'uuid'],
            'name' => ['nullable', 'string', 'max:40'],
            'display_name' => ['nullable', 'string', 'max:40'],
            'professional_id' => ['nullable', 'uuid'],
            'service_ids' => ['nullable', 'array', 'max:5'],
            'service_ids.*' => ['uuid'],
        ]);
        $unit = $this->unit((string) $data['unit_id']);
        if (! $this->access->canManage($unit)) {
            throw new AuthorizationException;
        }
        $visit = $this->queue->walkIn($unit, $data, $this->actor($request));

        return (new VisitResource($visit->load(self::WITH)))->response()->setStatusCode(201);
    }

    public function callNext(Request $request): VisitResource
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'professional_id' => ['nullable', 'uuid'],
            'station_id' => ['nullable', 'uuid'],
            'request_id' => ['required', 'uuid'],
        ]);
        $unit = $this->unit((string) $data['unit_id']);
        // Sem profissional informado: quem chama é o próprio profissional vinculado.
        $professionalId = $data['professional_id'] ?? $this->access->ownProfessionalId();
        if ($professionalId === null || ! $this->access->canCallFor($unit, (string) $professionalId)) {
            throw new AuthorizationException('Você não pode chamar clientes para este profissional.');
        }
        $visit = $this->queue->callNext($unit, (string) $professionalId, $data['station_id'] ?? null, (string) $data['request_id']);

        return new VisitResource($visit->load(self::WITH));
    }

    public function transition(Request $request, string $visit): VisitResource
    {
        $data = $request->validate(['action' => ['required', Rule::in(['recall', 'missed', 'requeue', 'left', 'start', 'finish'])]]);
        $model = Visit::query()->with(self::WITH)->find($visit);
        if (! $model || ! $this->access->canView($model->unit)) {
            throw new NotFoundHttpException;
        }

        return new VisitResource($this->queue->transition($model, (string) $data['action'])->load(self::WITH));
    }

    /** Cadeira do dia, sugestão e se é preciso perguntar (1.13, D3–D4). */
    public function dayStation(Request $request): JsonResponse
    {
        $data = $request->validate(['unit_id' => ['required', 'uuid'], 'professional_id' => ['nullable', 'uuid']]);
        $unit = $this->unit((string) $data['unit_id']);
        $professionalId = $data['professional_id'] ?? $this->access->ownProfessionalId();
        if ($professionalId === null || ! $this->access->canCallFor($unit, (string) $professionalId)) {
            return response()->json(['data' => null]); // quem não chama não precisa de cadeira
        }

        return response()->json(['data' => $this->describeDayStation($unit, (string) $professionalId)]);
    }

    public function setDayStation(Request $request, SetDayStation $set): JsonResponse
    {
        $data = $request->validate(['unit_id' => ['required', 'uuid'], 'professional_id' => ['nullable', 'uuid'], 'station_id' => ['required', 'uuid']]);
        $unit = $this->unit((string) $data['unit_id']);
        $professionalId = $data['professional_id'] ?? $this->access->ownProfessionalId();
        if ($professionalId === null || ! $this->access->canCallFor($unit, (string) $professionalId)) {
            throw new AuthorizationException('Você não pode definir a cadeira deste profissional.');
        }
        $set->handle($unit, (string) $professionalId, (string) $data['station_id'], $this->actor($request));

        return response()->json(['data' => $this->describeDayStation($unit, (string) $professionalId)]);
    }

    /** @return array<string, mixed> */
    private function describeDayStation(Unit $unit, string $professionalId): array
    {
        $current = DayStation::current($unit, $professionalId);
        $stations = Station::query()->where('unit_id', $unit->id)->where('status', Station::STATUS_ACTIVE)->orderBy('name')->get();

        return [
            'professional_id' => $professionalId,
            'station' => $current ? ['id' => $current->id, 'name' => $current->name, 'sector' => $current->sector] : null,
            'suggested_station_id' => $current !== null ? $current->id : DayStation::suggested($unit, $professionalId)?->id,
            'needs_choice' => $current === null && $stations->isNotEmpty(),
            'shared_with' => $current ? DayStation::sharedWith($unit, $current->id, $professionalId) : [],
            'stations' => $stations->map(fn (Station $s) => ['id' => $s->id, 'name' => $s->name, 'sector' => $s->sector])->values(),
        ];
    }

    private function unit(string $id): Unit
    {
        $unit = $this->context->accessibleUnit($id);
        if (! $unit || $unit->status !== 'active') {
            throw new NotFoundHttpException;
        }

        return $unit;
    }

    /** @return list<Unit> */
    private function visibleUnits(): array
    {
        $ids = $this->context->accessibleUnitIds();
        $units = Unit::query()->where('status', 'active')->when($ids !== null, fn ($q) => $q->whereKey($ids ?? []))->orderBy('name')->get();

        return array_values($units->filter(fn (Unit $u) => $this->access->canView($u))->all());
    }

    private function actor(Request $request): string
    {
        /** @var User $user */
        $user = $request->user();

        return $user->id;
    }
}
