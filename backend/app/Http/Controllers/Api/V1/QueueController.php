<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Queue\ManageQueue;
use App\Domain\Queue\QueueAccess;
use App\Domain\Queue\QueueBoard;
use App\Http\Controllers\Controller;
use App\Http\Resources\VisitResource;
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
