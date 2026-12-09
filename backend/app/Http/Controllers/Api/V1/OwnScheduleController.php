<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Schedules\OwnSchedule;
use App\Actions\Schedules\TimeOffRequests;
use App\Domain\Agenda\ProfessionalDay;
use App\Http\Controllers\Controller;
use App\Models\ExtraHour;
use App\Models\Professional;
use App\Models\TimeBlock;
use App\Models\TimeOffRequest;
use App\Models\Unit;
use App\Models\User;
use App\Support\Time\MinuteOfDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Meus horários (1.19): tudo do próprio barbeiro, pelo vínculo do acesso (H1). */
final class OwnScheduleController extends Controller
{
    /** Dias mostrados na tela. */
    private const DAYS = 14;

    public function __construct(
        private readonly OwnSchedule $schedule,
        private readonly TimeOffRequests $timeOff,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['unit_id' => ['nullable', 'uuid']]);
        $professional = $this->schedule->professional();
        $unit = $this->schedule->unit($professional, $data['unit_id'] ?? null);

        return response()->json(['data' => $this->overview($professional, $unit)]);
    }

    public function storeBlock(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d'],
            'start' => ['required', 'date_format:H:i'], 'end' => ['required', 'date_format:H:i'], 'note' => ['nullable', 'string', 'max:120'],
        ]);
        $professional = $this->schedule->professional();
        $unit = $this->schedule->unit($professional, $data['unit_id']);
        $this->schedule->createBlock($professional, $unit, $data['date'], $data['start'], $data['end'], $data['note'] ?? null, $this->actor($request));

        return response()->json(['data' => $this->overview($professional, $unit)], 201);
    }

    public function destroyBlock(string $block): Response
    {
        $this->schedule->deleteBlock($this->schedule->professional(), $block);

        return response()->noContent();
    }

    public function closeDay(Request $request): JsonResponse
    {
        $data = $request->validate(['unit_id' => ['required', 'uuid']]);
        $professional = $this->schedule->professional();
        $unit = $this->schedule->unit($professional, $data['unit_id']);
        $this->schedule->closeDay($professional, $unit, $this->actor($request));

        return response()->json(['data' => $this->overview($professional, $unit)]);
    }

    public function reopenDay(Request $request): JsonResponse
    {
        $data = $request->validate(['unit_id' => ['required', 'uuid']]);
        $professional = $this->schedule->professional();
        $unit = $this->schedule->unit($professional, $data['unit_id']);
        $this->schedule->reopenDay($professional, $unit, $this->actor($request));

        return response()->json(['data' => $this->overview($professional, $unit)]);
    }

    public function storeExtra(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d'],
            'start' => ['required', 'date_format:H:i'], 'end' => ['required', 'date_format:H:i'],
        ]);
        $professional = $this->schedule->professional();
        $unit = $this->schedule->unit($professional, $data['unit_id']);
        $this->schedule->createExtra($professional, $unit, $data['date'], $data['start'], $data['end'], $this->actor($request));

        return response()->json(['data' => $this->overview($professional, $unit)], 201);
    }

    public function destroyExtra(string $extra): Response
    {
        $this->schedule->deleteExtra($this->schedule->professional(), $extra);

        return response()->noContent();
    }

    public function requestTimeOff(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(TimeOffRequest::KINDS)],
            'start_date' => ['required', 'date_format:Y-m-d'], 'end_date' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $professional = $this->schedule->professional();
        /** @var array{kind: string, start_date: string, end_date: string, note?: string|null} $data */
        $created = $this->timeOff->request($professional, $data, $this->actor($request));

        return response()->json(['data' => self::describeRequest($created, true)], 201);
    }

    public function cancelTimeOff(string $timeOff): JsonResponse
    {
        $request = $this->timeOff->cancel($this->schedule->professional(), $timeOff);

        return response()->json(['data' => self::describeRequest($request, true)]);
    }

    /** @return array<string, mixed> */
    public static function describeRequest(TimeOffRequest $r, bool $own): array
    {
        return [
            'id' => $r->id,
            'kind' => $r->kind,
            'kind_label' => TimeBlock::label($r->kind),
            'period_label' => TimeOffRequests::periodLabel($r),
            'start_date' => $r->start_date->toDateString(),
            'end_date' => $r->end_date->toDateString(),
            'note' => $r->note,
            'status' => $r->status,
            'status_label' => TimeOffRequest::statusLabel($r->status),
            'decision_note' => $r->decision_note,
            'allowed_actions' => $own && $r->status === TimeOffRequest::PENDING ? ['cancel'] : [],
        ];
    }

    /** @return array<string, mixed> */
    private function overview(Professional $professional, Unit $unit): array
    {
        $tz = $unit->timezone;
        $today = CarbonImmutable::now()->setTimezone($tz)->startOfDay();
        $now = CarbonImmutable::now();
        $end = $today->addDays(self::DAYS);
        $fmt = fn (CarbonImmutable $d) => $d->setTimezone($tz)->format('H:i');

        $blocks = TimeBlock::query()->where('professional_id', $professional->id)->where('ends_at', '>', $now)->where('starts_at', '<', $end)->orderBy('starts_at')->get();
        $extras = ExtraHour::query()->where('professional_id', $professional->id)->where('unit_id', $unit->id)->where('ends_at', '>', $now)->where('starts_at', '<', $end)->orderBy('starts_at')->get();

        $days = [];
        for ($i = 0; $i < self::DAYS; $i++) {
            $dayStart = $today->addDays($i);
            $dayEnd = $dayStart->addDay();
            $day = ProfessionalDay::load($professional, $unit, $dayStart);
            $dayBlocks = $blocks->filter(fn (TimeBlock $b) => $b->starts_at < $dayEnd && $b->ends_at > $dayStart);
            $off = $dayBlocks->first(fn (TimeBlock $b) => $b->all_day);
            $days[] = [
                'date' => $dayStart->toDateString(),
                'label' => $i === 0 ? 'Hoje' : ($i === 1 ? 'Amanhã' : ucfirst($dayStart->translatedFormat('D, d/m'))),
                'work' => array_map(fn (array $r) => MinuteOfDay::format($r[0]).'–'.MinuteOfDay::format($r[1]), $day->bookable()),
                'off_label' => $off ? TimeBlock::label($off->kind) : null,
                'appointments' => $day->appointments->where('status', 'scheduled')->count(),
                'blocks' => $dayBlocks->reject(fn (TimeBlock $b) => $b->all_day)->map(fn (TimeBlock $b) => [
                    'id' => $b->id,
                    'label' => $fmt(CarbonImmutable::instance(max($b->starts_at, $dayStart))).'–'.($b->ends_at >= $dayEnd ? 'fim do dia' : $fmt(CarbonImmutable::instance($b->ends_at))),
                    'kind_label' => $b->source === 'close_day' ? 'Dia encerrado' : TimeBlock::label($b->kind),
                    'note' => $b->source === 'self' ? $b->note : null,
                    'removable' => $b->source === 'self',
                ])->values()->all(),
                'extras' => $extras->filter(fn (ExtraHour $e) => $e->starts_at < $dayEnd && $e->ends_at > $dayStart)->map(fn (ExtraHour $e) => [
                    'id' => $e->id, 'label' => $fmt(CarbonImmutable::instance($e->starts_at)).'–'.$fmt(CarbonImmutable::instance($e->ends_at)),
                ])->values()->all(),
            ];
        }

        $closed = $this->schedule->dayClosed($professional, $unit);
        $requests = TimeOffRequest::query()->where('professional_id', $professional->id)
            ->where(fn ($q) => $q->where('status', TimeOffRequest::PENDING)->orWhere('end_date', '>=', $today->toDateString()))
            ->orderBy('start_date')->limit(20)->get();

        return [
            'professional' => ['id' => $professional->id, 'name' => $professional->display_name],
            'unit' => ['id' => $unit->id, 'name' => $unit->name],
            'units' => $professional->units->where('status', Unit::STATUS_ACTIVE)->sortBy('name')->map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name])->values()->all(),
            'today' => $today->toDateString(),
            'max_date' => $today->addDays(OwnSchedule::DAYS_AHEAD)->toDateString(),
            'day_closed' => $closed,
            'days' => $days,
            'requests' => $requests->map(fn (TimeOffRequest $r) => self::describeRequest($r, true))->all(),
            'approves_own' => $this->timeOff->canDecideFor($professional), // H14: o pedido vale na hora
            'allowed_actions' => ['block', 'extra', 'time_off', $closed ? 'reopen_day' : 'close_day'],
        ];
    }

    private function actor(Request $request): string
    {
        /** @var User $user */
        $user = $request->user();

        return $user->id;
    }
}
