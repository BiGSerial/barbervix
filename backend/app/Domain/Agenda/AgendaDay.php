<?php

namespace App\Domain\Agenda;

use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use App\Models\Professional;
use App\Models\TimeBlock;
use App\Models\Unit;
use App\Models\UnitHour;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Agenda de um dia numa unidade, pronta para desenhar: o servidor posiciona tudo
 * em minutos desde a meia-noite local. A interface não calcula horários.
 */
final class AgendaDay
{
    public function __construct(private readonly AgendaAccess $access) {}

    /** @return array<string, mixed> */
    public function build(Unit $unit, string $date, Request $request, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $scope = $this->access->viewScope($unit);
        $dayStart = Availability::dayStart($unit, $date);
        $localNow = $now->setTimezone($unit->timezone);
        $isToday = $localNow->toDateString() === $dayStart->toDateString();

        $professionals = $scope === 'own'
            ? Availability::professionalsOf($unit, $this->access->ownProfessionalId())
            : Availability::professionalsOf($unit);
        // Quem não está mais ativo mas tem horário marcado no dia continua visível.
        if ($scope === 'unit') {
            $ids = array_map(fn (Professional $p) => $p->id, $professionals);
            $extra = Professional::query()->whereNotIn('id', $ids)->whereHas('units', fn ($q) => $q->where('units.id', $unit->id))
                ->whereIn('id', Appointment::query()->where('unit_id', $unit->id)->where('status', Appointment::SCHEDULED)
                    ->where('starts_at', '>=', $dayStart)->where('starts_at', '<', $dayStart->addDay())->select('professional_id'))
                ->get()->all();
            $professionals = [...$professionals, ...array_values($extra)];
        }

        $columns = [];
        $edges = [];
        foreach ($professionals as $professional) {
            $day = ProfessionalDay::load($professional, $unit, $dayStart);
            $appointments = [];
            foreach ($day->appointments as $a) {
                $start = ProfessionalDay::minute($dayStart, CarbonImmutable::instance($a->starts_at));
                $end = ProfessionalDay::minute($dayStart, CarbonImmutable::instance($a->ends_at));
                $edges[] = $start;
                $edges[] = $end;
                $base = ['start_min' => $start, 'end_min' => $end, 'blocked_until_min' => ProfessionalDay::minute($dayStart, CarbonImmutable::instance($a->blocked_until))];
                // Horário em outra unidade aparece só como ocupado, sem dados do cliente.
                $appointments[] = $a->unit_id === $unit->id
                    ? [...$base, 'other_unit' => null, 'appointment' => (new AppointmentResource($a))->toArray($request)]
                    : [...$base, 'other_unit' => $a->unit->name, 'appointment' => null];
            }
            foreach ($day->work as [$s, $e]) {
                $edges[] = $s;
                $edges[] = $e;
            }
            $columns[] = [
                'id' => $professional->id,
                'name' => $professional->display_name,
                'active' => $professional->isActive(),
                'work' => self::ranges($day->work),
                'breaks' => self::ranges($day->breaks),
                'blocks' => array_map(fn ($b) => ['start_min' => $b[0], 'end_min' => $b[1], 'label' => TimeBlock::label($b[2]->kind)], $day->blocks),
                'appointments' => $appointments,
            ];
        }

        $hours = UnitHour::query()->where('unit_id', $unit->id)->where('weekday', $dayStart->dayOfWeek)->get();
        foreach ($hours as $h) {
            $edges[] = $h->start_min;
            $edges[] = $h->end_min;
        }
        $rangeStart = $edges === [] ? 8 * 60 : intdiv(min($edges), 60) * 60;
        $rangeEnd = $edges === [] ? 20 * 60 : (int) min(1440, ceil(max($edges) / 60) * 60);
        if ($rangeEnd - $rangeStart < 120) {
            $rangeEnd = min(1440, $rangeStart + 120);
        }

        $holiday = TimeBlock::query()->where('unit_id', $unit->id)->where('kind', 'holiday')
            ->where('starts_at', '<', $dayStart->addDay())->where('ends_at', '>', $dayStart)->first();

        return [
            'unit' => ['id' => $unit->id, 'name' => $unit->name, 'timezone' => $unit->timezone],
            'date' => $dayStart->toDateString(),
            'date_label' => ucfirst($dayStart->translatedFormat('l, j \d\e F')),
            'previous_date' => $dayStart->subDay()->toDateString(),
            'next_date' => $dayStart->addDay()->toDateString(),
            'today' => $localNow->toDateString(),
            'is_today' => $isToday,
            'now_min' => $isToday ? ProfessionalDay::minute($dayStart, $now) : null,
            'range' => ['start_min' => $rangeStart, 'end_min' => $rangeEnd],
            'slot_interval_min' => $unit->slot_interval_min,
            'closed_label' => $holiday ? TimeBlock::label('holiday') : null,
            'scope' => $scope,
            'professionals' => $columns,
            'allowed_actions' => $this->access->canManage($unit) && $unit->status === 'active' ? ['create'] : [],
        ];
    }

    /**
     * @param  list<array{0: int, 1: int}>  $ranges
     * @return list<array{start_min: int, end_min: int}>
     */
    private static function ranges(array $ranges): array
    {
        return array_map(fn ($r) => ['start_min' => $r[0], 'end_min' => $r[1]], $ranges);
    }
}
