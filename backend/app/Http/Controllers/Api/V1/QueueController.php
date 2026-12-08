<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Queue\CloseQueue;
use App\Actions\Queue\ManageQueue;
use App\Actions\Queue\SetDayStation;
use App\Domain\Agenda\Availability;
use App\Domain\Queue\DayStation;
use App\Domain\Queue\QueueAccess;
use App\Domain\Queue\QueueBoard;
use App\Domain\Queue\QueuePlanner;
use App\Http\Controllers\Controller;
use App\Http\Resources\VisitResource;
use App\Models\Professional;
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

    /** Remanejar (1.18b, R7–R10). */
    public function reassign(Request $request, string $visit): VisitResource
    {
        $data = $request->validate([
            'professional_id' => ['present', 'nullable', 'uuid'],
            'priority' => ['required', 'boolean'],
        ]);
        $model = Visit::query()->with(self::WITH)->find($visit);
        if (! $model || ! $this->access->canView($model->unit)) {
            throw new NotFoundHttpException;
        }

        return new VisitResource($this->queue->reassign($model, $data['professional_id'] ?? null, (bool) $data['priority'])->load(self::WITH));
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

    /** Encerrar a fila do dia: da unidade ou de um barbeiro (1.18, F1–F4). */
    public function close(Request $request, CloseQueue $close): JsonResponse
    {
        [$unit, $professional] = $this->closureTarget($request);
        $close->close($unit, $professional, $this->actor($request));

        return response()->json(['data' => ['closed' => true]]);
    }

    public function reopen(Request $request, CloseQueue $close): JsonResponse
    {
        [$unit, $professional] = $this->closureTarget($request);
        $close->reopen($unit, $professional, $this->actor($request));

        return response()->json(['data' => ['closed' => false]]);
    }

    /** Previsão antes de confirmar um encaixe (1.18, F16). */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'professional_id' => ['nullable', 'uuid'],
            'service_ids' => ['nullable', 'array', 'max:5'],
            'service_ids.*' => ['uuid'],
        ]);
        $unit = $this->unit((string) $data['unit_id']);
        if (! $this->access->canManage($unit)) {
            throw new AuthorizationException;
        }
        $names = collect(Availability::professionalsOf($unit))->mapWithKeys(fn (Professional $p) => [$p->id => $p->display_name])->all();
        $professionalId = isset($data['professional_id']) ? (string) $data['professional_id'] : null;
        if ($professionalId !== null && ! isset($names[$professionalId])) {
            throw new NotFoundHttpException;
        }
        $plan = QueuePlanner::build($unit, null, [
            'professional_id' => $professionalId,
            'service_ids' => array_values(array_map('strval', (array) ($data['service_ids'] ?? []))),
        ]);
        $entry = QueueBoard::describePlan($plan, $plan->entries['hypothetical'] ?? null, $names);
        if ($entry !== null) {
            $entry['sentence'] = match (true) {
                $entry['kind'] === 'unassigned' => 'Nenhum barbeiro livre hoje para este atendimento: fica aguardando quem puder atender.',
                $entry['time'] === null => "{$entry['professional_name']} está fora do horário agora.",
                $entry['wait_min'] === 0 => ($entry['kind'] === 'preferred' ? 'Com ' : 'Vai com ')."{$entry['professional_name']}, pode ser atendido agora.",
                default => ($entry['kind'] === 'preferred' ? 'Com ' : 'Vai com ')."{$entry['professional_name']}, por volta das {$entry['time']} (~{$entry['wait_min']} min).",
            };
        }

        return response()->json(['data' => $entry]);
    }

    /** @return array{0: Unit, 1: Professional|null} */
    private function closureTarget(Request $request): array
    {
        $data = $request->validate(['unit_id' => ['required', 'uuid'], 'professional_id' => ['nullable', 'uuid']]);
        $unit = $this->unit((string) $data['unit_id']);
        if (! isset($data['professional_id'])) {
            if (! $this->access->canManage($unit)) {
                throw new AuthorizationException('Só a recepção ou a gerência encerra a fila da unidade.');
            }

            return [$unit, null];
        }
        $professional = collect(Availability::professionalsOf($unit, (string) $data['professional_id']))->first()
            ?? throw new NotFoundHttpException;
        // O próprio barbeiro (qualquer perfil, pelo vínculo) ou quem gerencia a fila (F2).
        $own = $this->access->ownProfessionalId() === $professional->id && $this->access->canCallFor($unit, $professional->id);
        if (! $own && ! $this->access->canManage($unit)) {
            throw new AuthorizationException('Você não pode encerrar a fila deste barbeiro.');
        }

        return [$unit, $professional];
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
