<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Queue\ManageQueue;
use App\Domain\Queue\CheckInLink;
use App\Domain\Queue\QueueAccess;
use App\Domain\Queue\QueuePlanner;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Organization;
use App\Models\Visit;
use App\Support\Geo;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use App\Support\UserPhoto;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Check-in pelo link do agendamento, sem login (regras P2–P5).
 * Mostra só o necessário: barbearia, unidade, horário e primeiro nome do cliente.
 */
final class PublicCheckInController extends Controller
{
    /** Margem máxima somada ao raio por causa da imprecisão do GPS. */
    private const ACCURACY_SLACK_M = 50;

    private const MAX_ACCURACY_M = 200;

    public function __construct(private readonly TenantContext $context) {}

    public function show(string $token): JsonResponse
    {
        return response()->json(['data' => $this->describe($this->resolve($token))]);
    }

    public function store(Request $request, string $token, ManageQueue $queue): JsonResponse
    {
        // Coordenadas usadas só nesta conta e descartadas: não vão para banco, auditoria nem log.
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['required', 'numeric', 'min:0'],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        $appointment = $this->resolve($token);
        $unit = $appointment->unit;
        if ($unit->latitude === null || $unit->longitude === null) {
            throw new BusinessRuleException('checkin_by_link_unavailable', 'Esta unidade faz o check-in só na recepção.', 409);
        }
        if ((float) $data['accuracy'] > self::MAX_ACCURACY_M) {
            throw new BusinessRuleException('low_accuracy', 'Não conseguimos sua localização com precisão. Ative o GPS e tente de novo, ou avise a recepção.');
        }
        $distance = Geo::distanceMeters((float) $data['latitude'], (float) $data['longitude'], (float) $unit->latitude, (float) $unit->longitude);
        if ($distance > $unit->checkin_radius_m + min((float) $data['accuracy'], self::ACCURACY_SLACK_M)) {
            throw new BusinessRuleException('out_of_range', 'Parece que você ainda não está na barbearia (cerca de '.$this->roughDistance($distance).'). Tente de novo quando chegar.');
        }
        $queue->checkIn($appointment, 'link', null, null, isset($data['display_name']) ? (string) $data['display_name'] : null);

        return response()->json(['data' => $this->describe($appointment->refresh()->load(['unit', 'client', 'visit.station', 'visit.unit', 'items', 'professional']))]);
    }

    private function resolve(string $token): Appointment
    {
        $payload = CheckInLink::verify($token);
        if ($payload === null) {
            throw new BusinessRuleException('invalid_link', 'Link inválido ou vencido. Fale com a recepção.', 404);
        }
        $appointment = $this->context->withoutTenancy(fn () => Appointment::query()->with(['unit', 'client', 'visit.station', 'visit.unit', 'items', 'professional'])->find($payload['appointment_id']));
        $organization = $appointment ? $this->context->withoutTenancy(fn () => Organization::query()->find($appointment->organization_id)) : null;
        if (! $appointment || ! $organization) {
            throw new BusinessRuleException('invalid_link', 'Link inválido ou vencido. Fale com a recepção.', 404);
        }
        $this->context->set($organization, null);

        return $appointment;
    }

    /** @return array<string, mixed> */
    private function describe(Appointment $a): array
    {
        $unit = $a->unit;
        $organization = $this->context->organization();
        $start = CarbonImmutable::instance($a->starts_at)->setTimezone($unit->timezone);
        $now = CarbonImmutable::now();

        $state = match (true) {
            $a->visit !== null => 'checked_in',
            $a->status !== Appointment::SCHEDULED => 'closed',
            $now->greaterThanOrEqualTo(CarbonImmutable::instance($a->ends_at)) => 'closed',
            $now->lessThan($start->subMinutes(QueueAccess::EARLY_CHECKIN_MIN)) => 'too_early',
            $unit->latitude === null => 'reception_only',
            default => 'open',
        };

        return [
            'organization' => ['name' => $organization->publicName(), 'palette' => $organization->branding()['palette']],
            'unit' => ['name' => $unit->name, 'city' => $unit->city],
            'first_name' => explode(' ', trim($a->client->name))[0],
            'display_name' => $a->client->display_name,
            'when_label' => ucfirst($start->translatedFormat('l, d/m')).' às '.$start->format('H:i'),
            'state' => $state,
            'presence_label' => $a->visit ? ($a->visit->status === Visit::WAITING
                ? ($a->visit->priority_at !== null
                    ? 'Você está na fila, com a prioridade do seu horário. Aguarde ser chamado.'
                    : 'Você está na fila. Como o check-in foi depois do prazo, você entrou no fim da fila.')
                : Visit::statusLabel($a->visit->status)) : null,
            // 1.18b: até quando o check-in mantém a prioridade do horário.
            'deadline_label' => 'Faça o check-in até as '.$start->addMinutes($unit->checkin_deadline_min)->format('H:i').' para manter a prioridade do seu horário.',
            'opens_at' => $start->subMinutes(QueueAccess::EARLY_CHECKIN_MIN)->format('H:i'),
            'radius_m' => $unit->checkin_radius_m,
            // 1.36: o que o cliente vê do próprio horário. Foto do profissional só se ele liberou para a TV.
            'professional' => [
                'name' => $a->professional->display_name,
                'photo_url' => UserPhoto::forProfessionals([$a->professional->id], forTv: true)[$a->professional->id] ?? null,
            ],
            'services' => $a->items->sortBy('position')->map(fn ($i) => ['name' => $i->name, 'duration_min' => $i->duration_min])->values(),
            'estimated_total_label' => Money::format($a->estimated_total_cents),
            'queue' => $a->visit ? $this->queueStatus($a->visit, $now) : null,
        ];
    }

    /**
     * Situação do cliente na fila, só com números (nada sobre outros clientes) (1.36, C3).
     *
     * @return array<string, mixed>
     */
    private function queueStatus(Visit $visit, CarbonImmutable $now): array
    {
        $out = ['status' => $visit->status, 'label' => Visit::statusLabel($visit->status), 'ahead' => null, 'eta' => null, 'station' => null];
        if ($visit->status === Visit::WAITING) {
            $plan = QueuePlanner::build($visit->unit, null, null, $now);
            $mine = $plan->entries[$visit->id] ?? null;
            if ($mine !== null && $mine['start'] !== null) {
                $out['eta'] = $plan->waitMinutes($mine['start']) === 0 ? 'agora' : '~'.$plan->at($mine['start'])->format('H:i');
                $out['ahead'] = count(array_filter($plan->entries, fn ($e) => $e['professional_id'] === $mine['professional_id']
                    && $e['start'] !== null && $e['start'] < $mine['start']));
            }
        }
        if ($visit->status === Visit::CALLED) {
            $out['station'] = $visit->station?->name;
        }

        return $out;
    }

    private function roughDistance(float $meters): string
    {
        return $meters >= 1000 ? number_format($meters / 1000, 1, ',', '.').' km' : (int) (round($meters / 50) * 50).' m';
    }
}
