<?php

namespace App\Domain\Queue;

use App\Domain\Agenda\Availability;
use App\Domain\Agenda\ProfessionalDay;
use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Unit;
use App\Models\Visit;
use App\Support\Time\Intervals;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Plano da fila (1.18, F7–F15): com quem e a que horas cada cliente que aguarda deve ser atendido.
 *
 * Não é gravado: é refeito a cada consulta e a cada chamada, por isso está sempre recalculado.
 * Trabalha em minutos desde a meia-noite local da unidade.
 *
 * @phpstan-import-type Range from Intervals
 *
 * @phpstan-type Entry array{professional_id: string|null, start: int|null, kind: 'preferred'|'suggested'|'unassigned'}
 */
final class QueuePlanner
{
    /** Duração prevista quando nenhum serviço foi informado (F2 dos conceitos). */
    public const DEFAULT_DURATION_MIN = 30;

    /** Em atendimento além da duração prevista: considera mais este tanto (F8). */
    public const OVERRUN_MIN = 5;

    /**
     * @var array<string, Entry>
     */
    public array $entries = [];

    /**
     * @var array<string, array{free: int|null, count: int, working: bool}>
     */
    public array $professionals = [];

    /**
     * Quem está no grupo da prioridade agora (1.18b, R3): vem antes dos encaixes na chamada.
     *
     * @var array<string, true>
     */
    private array $priority = [];

    /**
     * Ordem da fila (posição) de cada cliente, para desempate.
     *
     * @var array<string, int>
     */
    private array $order = [];

    /**
     * @var array<string, Professional>
     */
    private array $pros = [];

    /**
     * Onde cada barbeiro pode atender hoje.
     *
     * @var array<string, list<Range>>
     */
    private array $bookable = [];

    /**
     * Ocupado: agendamentos ainda não chegados + o que já foi planejado.
     *
     * @var array<string, list<Range>>
     */
    private array $busy = [];

    /**
     * A partir de quando cada barbeiro fica livre.
     *
     * @var array<string, int>
     */
    private array $from = [];

    /**
     * professional_id => [service_id => duração própria ou null].
     *
     * @var array<string, array<string, int|null>>
     */
    private array $performs = [];

    /**
     * @var array<string, int>
     */
    private array $baseDuration = [];

    private int $now;

    private function __construct(
        private readonly Unit $unit,
        private readonly QueueClosures $closures,
        private readonly ?string $caller,
    ) {}

    /**
     * @param  string|null  $caller  barbeiro que está chamando agora (F13): livre agora e até o fim do dia
     * @param  array{professional_id: string|null, service_ids: list<string>}|null  $hypothetical  encaixe para a previsão (F16)
     */
    public static function build(Unit $unit, ?string $caller = null, ?array $hypothetical = null, ?CarbonImmutable $now = null): self
    {
        $now ??= CarbonImmutable::now();
        $plan = new self($unit, QueueClosures::today($unit, $now), $caller);
        $plan->run($now, $hypothetical);

        return $plan;
    }

    /**
     * IDs para o barbeiro chamar, na ordem (F13): primeiro os planejados para ele (os com prioridade
     * antes, pela ordem da fila — 1.18b, R3; os demais pela previsão); depois os "aguardando um barbeiro
     * livre" que ele pode atender.
     *
     * @return list<string>
     */
    public function callOrderFor(string $professionalId): array
    {
        $mine = [];
        $loose = [];
        foreach ($this->entries as $id => $entry) {
            if ($id === 'hypothetical') {
                continue;
            }
            if ($entry['professional_id'] === $professionalId) {
                $mine[] = $id;
            } elseif ($entry['kind'] === 'unassigned' && $this->canPerformVisit($professionalId, $id)) {
                $loose[] = $id;
            }
        }
        $key = fn (string $id) => isset($this->priority[$id])
            ? [0, $this->order[$id], 0]
            : [1, $this->entries[$id]['start'] ?? PHP_INT_MAX, $this->order[$id]];
        usort($mine, fn ($a, $b) => $key($a) <=> $key($b));

        return [...$mine, ...$loose];
    }

    public function at(int $minute): CarbonImmutable
    {
        return CarbonImmutable::now()->setTimezone($this->unit->timezone)->startOfDay()->addMinutes($minute);
    }

    /** Minutos até o início previsto, arredondados para 5 (F17). */
    public function waitMinutes(int $start): int
    {
        return (int) (ceil(max(0, $start - $this->now) / 5) * 5);
    }

    public function nowMinute(): int
    {
        return $this->now;
    }

    /**
     * @var array<string, list<string>>
     */
    private array $visitServices = [];

    /**
     * @var array<string, int>
     */
    private array $visitFixedDuration = [];

    /** @param  array{professional_id: string|null, service_ids: list<string>}|null  $hypothetical */
    private function run(CarbonImmutable $now, ?array $hypothetical): void
    {
        $unit = $this->unit;
        $dayStart = $now->setTimezone($unit->timezone)->startOfDay();
        $this->now = ProfessionalDay::minute($dayStart, $now);

        foreach (Availability::professionalsOf($unit) as $pro) {
            $this->pros[$pro->id] = $pro;
        }
        $proIds = array_keys($this->pros);

        foreach (DB::table('professional_service')->whereIn('professional_id', $proIds)->get(['professional_id', 'service_id', 'duration_min']) as $row) {
            $this->performs[$row->professional_id][$row->service_id] = $row->duration_min === null ? null : (int) $row->duration_min;
        }
        $this->baseDuration = Service::query()->pluck('duration_min', 'id')->map(fn ($d) => (int) $d)->all();

        // Quem está com cliente: chamado ou em atendimento (F8).
        $active = Visit::query()->with('appointment.items')->where('unit_id', $unit->id)
            ->whereIn('status', [Visit::CALLED, Visit::IN_SERVICE])->where('checked_in_at', '>=', $dayStart)->get();

        foreach ($this->pros as $id => $pro) {
            $day = ProfessionalDay::load($pro, $unit, $dayStart);
            $isCaller = $id === $this->caller;
            $this->bookable[$id] = $isCaller ? [[$this->now, 1440]] : $day->bookable();
            // Horário marcado de quem ainda não chegou fica reservado até o fim do prazo do check-in (F9; 1.18b, R4).
            $this->busy[$id] = array_values($day->appointments
                ->filter(fn (Appointment $a) => $a->status === Appointment::SCHEDULED && $a->visit === null
                    && CarbonImmutable::instance($a->blocked_until)->greaterThan($now)
                    && CarbonImmutable::instance($a->starts_at)->addMinutes($unit->checkin_deadline_min)->greaterThanOrEqualTo($now))
                ->map(fn (Appointment $a) => [
                    ProfessionalDay::minute($dayStart, CarbonImmutable::instance($a->starts_at)),
                    ProfessionalDay::minute($dayStart, CarbonImmutable::instance($a->blocked_until)),
                ])->all());

            $from = $this->now;
            $current = $isCaller ? null : $active->first(fn (Visit $v) => $v->professional_id === $id);
            if ($current !== null) {
                $duration = $this->durationOf($current, $id);
                $from = $current->status === Visit::IN_SERVICE && $current->started_at
                    ? max($this->now + self::OVERRUN_MIN, ProfessionalDay::minute($dayStart, CarbonImmutable::instance($current->started_at)) + $duration)
                    : $this->now + $duration;
            }
            $this->from[$id] = $from;
            $this->professionals[$id] = [
                'free' => $this->earliest($id, 1) === null ? null : max($from, (int) $this->earliest($id, 1)),
                'count' => 0,
                'working' => $day->work !== [] || $isCaller,
            ];
        }

        $waiting = QueueOrder::waiting($unit, null, $now)->with('appointment.items')->get();
        $position = 0;
        foreach ($waiting as $visit) {
            $this->order[$visit->id] = ++$position;
            if (QueueOrder::hasPriority($unit, $visit, $now)) {
                $this->priority[$visit->id] = true;
            }
            $this->plan($visit->id, $visit->preferred_professional_id, $this->servicesOf($visit), $this->fixedDurationOf($visit));
        }
        if ($hypothetical !== null) {
            $this->order['hypothetical'] = ++$position;
            $this->plan('hypothetical', $hypothetical['professional_id'], $hypothetical['service_ids'], null);
        }
    }

    /** @param  list<string>  $services */
    private function plan(string $id, ?string $preferred, array $services, ?int $fixedDuration): void
    {
        $this->visitServices[$id] = $services;
        if ($fixedDuration !== null) {
            $this->visitFixedDuration[$id] = $fixedDuration;
        }

        // Com preferência: sempre com o barbeiro dele (F10).
        if ($preferred !== null) {
            $start = isset($this->pros[$preferred]) ? $this->earliest($preferred, $this->durationFor($id, $preferred)) : null;
            $this->assign($id, $preferred, $start, 'preferred');

            return;
        }

        // Sem preferência: quem pode começar mais cedo (F11).
        $best = null;
        foreach ($this->pros as $pid => $pro) {
            if ($this->closures->professionalClosed($pid) || ! $this->canPerform($pid, $services)) {
                continue;
            }
            $start = $this->earliest($pid, $this->durationFor($id, $pid));
            if ($start === null) {
                continue;
            }
            $key = [$start, $pid === $this->caller ? 0 : 1, $this->professionals[$pid]['count'], $pro->display_name];
            if ($best === null || $key < $best[1]) {
                $best = [$pid, $key, $start];
            }
        }
        if ($best === null) {
            $this->entries[$id] = ['professional_id' => null, 'start' => null, 'kind' => 'unassigned']; // F12

            return;
        }
        $this->assign($id, $best[0], $best[2], 'suggested');
    }

    /** @param  'preferred'|'suggested'  $kind */
    private function assign(string $id, string $professionalId, ?int $start, string $kind): void
    {
        $this->entries[$id] = ['professional_id' => $professionalId, 'start' => $start, 'kind' => $kind];
        if (isset($this->professionals[$professionalId])) {
            $this->professionals[$professionalId]['count']++;
        }
        if ($start !== null) {
            $this->busy[$professionalId][] = [$start, $start + $this->durationFor($id, $professionalId)];
        }
    }

    /** Primeiro início em que o atendimento cabe no expediente, sem conflito (F9). */
    private function earliest(string $professionalId, int $duration): ?int
    {
        $from = $this->from[$professionalId] ?? $this->now;
        $busy = Intervals::merge($this->busy[$professionalId] ?? []);
        foreach ($this->bookable[$professionalId] ?? [] as [$open, $close]) {
            $s = max($from, $open);
            while ($s + $duration <= $close) {
                $conflict = null;
                foreach ($busy as [$b0, $b1]) {
                    if ($b0 < $s + $duration && $s < $b1) {
                        $conflict = $b1;
                        break;
                    }
                }
                if ($conflict === null) {
                    return $s;
                }
                $s = $conflict;
            }
        }

        return null;
    }

    private function durationFor(string $id, string $professionalId): int
    {
        if (isset($this->visitFixedDuration[$id])) {
            return $this->visitFixedDuration[$id];
        }
        $services = $this->visitServices[$id] ?? [];
        if ($services === []) {
            return self::DEFAULT_DURATION_MIN;
        }
        $total = 0;
        foreach ($services as $sid) {
            $total += $this->performs[$professionalId][$sid] ?? $this->baseDuration[$sid] ?? self::DEFAULT_DURATION_MIN;
        }

        return max(5, $total);
    }

    private function durationOf(Visit $visit, string $professionalId): int
    {
        $id = 'active:'.$visit->id;
        $this->visitServices[$id] = $this->servicesOf($visit);
        $fixed = $this->fixedDurationOf($visit);
        if ($fixed !== null) {
            $this->visitFixedDuration[$id] = $fixed;
        }

        return $this->durationFor($id, $professionalId);
    }

    /** @param  list<string>  $services */
    private function canPerform(string $professionalId, array $services): bool
    {
        foreach ($services as $sid) {
            if (! array_key_exists($sid, $this->performs[$professionalId] ?? [])) {
                return false;
            }
        }

        return true;
    }

    private function canPerformVisit(string $professionalId, string $id): bool
    {
        return $this->canPerform($professionalId, $this->visitServices[$id] ?? []);
    }

    /** @return list<string> */
    private function servicesOf(Visit $visit): array
    {
        if ($visit->appointment !== null) {
            return array_values($visit->appointment->items->pluck('service_id')->all());
        }

        return $visit->service_ids ?? [];
    }

    /** Agendado: a duração já calculada para o barbeiro dele no agendamento. */
    private function fixedDurationOf(Visit $visit): ?int
    {
        if ($visit->appointment === null) {
            return null;
        }
        /**
         * @var Collection<int, AppointmentService> $items
         */
        $items = $visit->appointment->items;

        return $items->isEmpty() ? null : (int) $items->sum('duration_min');
    }
}
