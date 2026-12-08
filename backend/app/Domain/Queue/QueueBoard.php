<?php

namespace App\Domain\Queue;

use App\Domain\Agenda\Availability;
use App\Http\Resources\AppointmentResource;
use App\Http\Resources\VisitResource;
use App\Models\Appointment;
use App\Models\Station;
use App\Models\Unit;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/** Quadro da fila de uma unidade, pronto para exibir. */
final class QueueBoard
{
    private const WITH = ['unit', 'appointment.items', 'appointment.client', 'client', 'preferredProfessional', 'professional', 'station', 'tab'];

    public function __construct(private readonly QueueAccess $access) {}

    /** @return array<string, mixed> */
    public function build(Unit $unit, Request $request): array
    {
        $now = CarbonImmutable::now();
        $dayStart = $now->setTimezone($unit->timezone)->startOfDay();

        $waiting = QueueOrder::waiting($unit)->with(self::WITH)->get();
        $position = 0;
        $waitingOut = $waiting->map(function (Visit $v) use (&$position, $request) {
            $resource = new VisitResource($v);
            $resource->position = ++$position;

            return $resource->toArray($request);
        })->values()->all();

        $today = Visit::query()->with(self::WITH)->where('unit_id', $unit->id)->where('checked_in_at', '>=', $dayStart);
        $active = (clone $today)->whereIn('status', [Visit::CALLED, Visit::IN_SERVICE])->orderBy('called_at')->get();
        $finished = (clone $today)->whereIn('status', [Visit::DONE, Visit::MISSED, Visit::LEFT])->orderByDesc('updated_at')->limit(15)->get();

        // Agendados de hoje que ainda não chegaram (não entram na fila; P7).
        $expected = Appointment::query()->with(['unit', 'professional', 'client', 'items', 'visit'])
            ->where('unit_id', $unit->id)->where('status', Appointment::SCHEDULED)->whereDoesntHave('visit')
            ->where('ends_at', '>', $now)->where('starts_at', '<', $dayStart->addDay())
            ->orderBy('starts_at')->limit(50)->get();

        $own = $this->access->ownProfessionalId();
        $professionals = [];
        foreach (Availability::professionalsOf($unit) as $p) {
            $current = $active->first(fn (Visit $v) => $v->professional_id === $p->id);
            $professionals[] = [
                'id' => $p->id,
                'name' => $p->display_name,
                'is_me' => $p->id === $own,
                'can_call' => $this->access->canCallFor($unit, $p->id),
                'busy' => $current !== null,
                'day_station_id' => DayStation::current($unit, $p->id)?->id, // 1.13
                'waiting_for' => $waiting->filter(fn (Visit $v) => $v->preferred_professional_id === null || $v->preferred_professional_id === $p->id)->count(),
            ];
        }
        usort($professionals, fn ($a, $b) => [$b['is_me'], $a['name']] <=> [$a['is_me'], $b['name']]);

        return [
            'unit' => ['id' => $unit->id, 'name' => $unit->name],
            'waiting' => $waitingOut,
            'active' => VisitResource::collection($active)->toArray($request),
            'finished' => VisitResource::collection($finished)->toArray($request),
            'expected' => AppointmentResource::collection($expected)->toArray($request),
            'professionals' => $professionals,
            'stations' => Station::query()->where('unit_id', $unit->id)->where('status', 'active')->orderBy('name')->get(['id', 'name'])->toArray(),
            'allowed_actions' => $this->access->canManage($unit) ? ['walk_in'] : [],
        ];
    }
}
