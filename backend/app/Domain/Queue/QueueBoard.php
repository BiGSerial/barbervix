<?php

namespace App\Domain\Queue;

use App\Domain\Agenda\Availability;
use App\Http\Resources\AppointmentResource;
use App\Http\Resources\VisitResource;
use App\Models\Appointment;
use App\Models\Station;
use App\Models\Unit;
use App\Models\Visit;
use App\Support\UserPhoto;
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
        $plan = QueuePlanner::build($unit, null, null, $now);
        $closures = QueueClosures::today($unit, $now);
        $names = [];
        foreach (Availability::professionalsOf($unit) as $p) {
            $names[$p->id] = $p->display_name;
        }
        $own = $this->access->ownProfessionalId();
        $manage = $this->access->canManage($unit);
        // 1.36, S1: quem só atende (sem controle da fila) vê apenas o que é dele: a própria fila,
        // os próprios chamados e agendados. Os outros clientes nem saem do servidor.
        $ownOnly = ! $manage && $own !== null;
        $mine = fn (Visit $v): bool => $v->professional_id === $own || $v->preferred_professional_id === $own
            || ($plan->entries[$v->id]['professional_id'] ?? null) === $own;

        $position = 0;
        $othersWaiting = 0;
        $waitingOut = [];
        foreach ($waiting as $v) {
            $position++;
            if ($ownOnly && ! $mine($v)) {
                $othersWaiting++;

                continue;
            }
            $resource = new VisitResource($v);
            $resource->position = $ownOnly ? count($waitingOut) + 1 : $position;
            $resource->plan = self::describePlan($plan, $plan->entries[$v->id] ?? null, $names);
            $waitingOut[] = $resource->toArray($request);
        }

        $today = Visit::query()->with(self::WITH)->where('unit_id', $unit->id)->where('checked_in_at', '>=', $dayStart)
            ->when($ownOnly, fn ($q) => $q->where('professional_id', $own));
        $active = (clone $today)->whereIn('status', [Visit::CALLED, Visit::IN_SERVICE])->orderBy('called_at')->get();
        $finished = (clone $today)->whereIn('status', [Visit::DONE, Visit::MISSED, Visit::LEFT])->orderByDesc('updated_at')->limit(15)->get();

        // Agendados de hoje que ainda não chegaram (não entram na fila; P7).
        $expected = Appointment::query()->with(['unit', 'professional', 'client', 'items', 'visit'])
            ->where('unit_id', $unit->id)->where('status', Appointment::SCHEDULED)->whereDoesntHave('visit')
            ->when($ownOnly, fn ($q) => $q->where('professional_id', $own))
            ->where('ends_at', '>', $now)->where('starts_at', '<', $dayStart->addDay())
            ->orderBy('starts_at')->limit(50)->get();

        $professionals = [];
        $pros = array_values(array_filter(Availability::professionalsOf($unit), fn ($p) => ! $ownOnly || $p->id === $own));
        $photos = UserPhoto::forProfessionals(array_map(fn ($p) => $p->id, $pros)); // 1.19b
        foreach ($pros as $p) {
            $current = $active->first(fn (Visit $v) => $v->professional_id === $p->id);
            $info = $plan->professionals[$p->id] ?? ['free' => null, 'count' => 0, 'working' => false];
            $closed = $closures->professionals[$p->id] ?? null;
            $canClose = $manage || ($p->id === $own && $this->access->canCallFor($unit, $p->id));
            $professionals[] = [
                'id' => $p->id,
                'name' => $p->display_name,
                'is_me' => $p->id === $own,
                'photo_url' => $photos[$p->id] ?? null,
                'can_call' => $this->access->canCallFor($unit, $p->id),
                'busy' => $current !== null,
                'day_station_id' => DayStation::current($unit, $p->id)?->id, // 1.13
                'waiting_for' => $info['count'], // clientes planejados para ele (1.18)
                'free_label' => $info['free'] === null ? null
                    : ($info['free'] <= $plan->nowMinute() ? 'Livre agora' : 'Livre às ~'.$plan->at($info['free'])->format('H:i')),
                'queue_closed' => QueueClosures::describe($closed, $unit),
                'allowed_actions' => $canClose ? [$closed ? 'reopen_queue' : 'close_queue'] : [],
            ];
        }
        usort($professionals, fn ($a, $b) => [$b['is_me'], $a['name']] <=> [$a['is_me'], $b['name']]);

        return [
            'unit' => ['id' => $unit->id, 'name' => $unit->name],
            // 1.36: 'own' = visão do profissional, só com os clientes dele; os demais viram só um número.
            'scope' => $ownOnly ? 'own' : 'unit',
            'others_waiting' => $ownOnly ? $othersWaiting : null,
            'waiting' => $waitingOut,
            'active' => VisitResource::collection($active)->toArray($request),
            'finished' => VisitResource::collection($finished)->toArray($request),
            'expected' => AppointmentResource::collection($expected)->toArray($request),
            'professionals' => $professionals,
            'stations' => Station::query()->where('unit_id', $unit->id)->where('status', 'active')->orderBy('name')->get(['id', 'name'])->toArray(),
            'queue_closed' => QueueClosures::describe($closures->unit, $unit),
            'unassigned' => $ownOnly ? 0 : count(array_filter($plan->entries, fn ($e) => $e['kind'] === 'unassigned')),
            'allowed_actions' => $manage
                ? [...($closures->unitClosed() ? [] : ['walk_in']), $closures->unitClosed() ? 'reopen_queue' : 'close_queue']
                : [],
        ];
    }

    /**
     * Com quem e quando, pronto para exibir (F16–F17).
     *
     * @param  array{professional_id: string|null, start: int|null, kind: string}|null  $entry
     * @param  array<string, string>  $names
     * @return array<string, mixed>|null
     */
    public static function describePlan(QueuePlanner $plan, ?array $entry, array $names): ?array
    {
        if ($entry === null) {
            return null;
        }
        $name = $entry['professional_id'] !== null ? ($names[$entry['professional_id']] ?? null) : null;
        $time = $entry['start'] !== null ? $plan->at($entry['start'])->format('H:i') : null;
        $wait = $entry['start'] !== null ? $plan->waitMinutes($entry['start']) : null;
        $when = $time === null ? 'fora do horário' : ($wait === 0 ? 'agora' : "~{$time}");

        return [
            'kind' => $entry['kind'],
            'professional_id' => $entry['professional_id'],
            'professional_name' => $name,
            'time' => $time,
            'wait_min' => $wait,
            'label' => match ($entry['kind']) {
                'preferred' => "Com {$name} · {$when}",
                'suggested' => "Sem preferência → {$name} · {$when}",
                default => 'Aguardando um barbeiro livre',
            },
        ];
    }
}
