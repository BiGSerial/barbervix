<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Agenda\AgendaAccess;
use App\Domain\Agenda\AgendaDay;
use App\Domain\Agenda\Availability;
use App\Domain\Agenda\ServiceSelection;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Unit;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use App\Support\Time\MinuteOfDay;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class AgendaController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AgendaAccess $access,
    ) {}

    /** Dia da agenda. Sem unit_id, usa a primeira unidade que a pessoa vê. */
    public function day(Request $request, AgendaDay $builder): JsonResponse
    {
        $data = $request->validate(['unit_id' => ['nullable', 'uuid'], 'date' => ['nullable', 'date_format:Y-m-d']]);
        $units = $this->visibleUnits();
        if ($units === []) {
            throw new AuthorizationException('Você não tem acesso à agenda.');
        }
        $unit = isset($data['unit_id'])
            ? (collect($units)->firstWhere('id', $data['unit_id']) ?? throw new NotFoundHttpException)
            : $units[0];
        $date = $data['date'] ?? CarbonImmutable::now($unit->timezone)->toDateString();

        return response()->json([
            'data' => $builder->build($unit, $date, $request),
            'meta' => ['units' => array_map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name], $units)],
        ]);
    }

    /** Horários livres (regras D1–D6). Para remarcar, informe appointment_id. */
    public function availability(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required_without:appointment_id', 'uuid'],
            'appointment_id' => ['nullable', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d'],
            'service_ids' => ['required_without:appointment_id', 'array', 'max:'.ServiceSelection::MAX_ITEMS],
            'service_ids.*' => ['uuid'],
            'professional_id' => ['nullable', 'uuid'],
        ]);

        $ignore = null;
        if (isset($data['appointment_id'])) {
            $appointment = Appointment::query()->with(['unit', 'items'])->findOrFail((string) $data['appointment_id']);
            $unit = $appointment->unit;
            $serviceIds = array_values($appointment->items->pluck('service_id')->all());
            $ignore = $appointment->id;
        } else {
            $unit = $this->context->accessibleUnit((string) $data['unit_id']) ?? throw new NotFoundHttpException;
            $serviceIds = array_values(array_map('strval', (array) $data['service_ids']));
        }
        if (! $this->access->canManage($unit)) {
            throw new AuthorizationException('Você não tem permissão para agendar nesta unidade.');
        }

        $selection = ServiceSelection::resolve($unit, $serviceIds);
        $day = Availability::forDay($unit, (string) $data['date'], $selection, $data['professional_id'] ?? null, $ignore);

        $times = [];
        $professionals = [];
        foreach ($day['professionals'] as $p) {
            $professionals[] = [
                'id' => $p['professional']->id,
                'name' => $p['professional']->display_name,
                'duration_min' => $p['duration_min'],
                'slots' => array_map(fn (int $m) => MinuteOfDay::format($m), $p['slots']),
                'reason' => $p['reason'],
                'reason_label' => Availability::reasonLabel($p['reason']),
            ];
            foreach ($p['slots'] as $m) {
                $times[$m][] = $p['professional']->id;
            }
        }
        ksort($times);
        $dayStart = Availability::dayStart($unit, $day['date']);

        return response()->json(['data' => [
            'date' => $day['date'],
            'date_label' => ucfirst($dayStart->translatedFormat('l, j \d\e F')),
            'estimated_total_label' => Money::format($selection->totalCents()),
            'professionals' => $professionals,
            'times' => array_map(fn ($m, $ids) => ['time' => MinuteOfDay::format($m), 'professional_ids' => $ids], array_keys($times), array_values($times)),
            'message' => match (true) {
                $professionals === [] => 'Nenhum profissional desta unidade faz todos os serviços escolhidos.',
                collect($professionals)->every(fn ($p) => $p['reason'] === 'queue_closed') => 'A fila foi encerrada hoje: não dá para agendar para hoje. Escolha outro dia.',
                default => null,
            },
        ]]);
    }

    /** @return list<Unit> */
    private function visibleUnits(): array
    {
        $ids = $this->context->accessibleUnitIds();
        $units = Unit::query()->where('status', 'active')->when($ids !== null, fn ($q) => $q->whereKey($ids ?? []))->orderBy('name')->get();

        return array_values($units->filter(fn (Unit $u) => $this->access->viewScope($u) !== null)->all());
    }
}
