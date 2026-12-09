<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Professionals\SaveProfessional;
use App\Actions\Schedules\OwnSchedule;
use App\Actions\Schedules\TimeOffRequests;
use App\Domain\Access\Permission;
use App\Http\Controllers\Controller;
use App\Models\TimeOffRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Gerência decide os pedidos de folga e férias (1.19, H13). */
final class TimeOffRequestController extends Controller
{
    public function __construct(
        private readonly TimeOffRequests $timeOff,
        private readonly SaveProfessional $professionals,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::SchedulesManage);
        $data = $request->validate(['status' => ['nullable', Rule::in(['pending', 'decided'])]]);
        $pending = ($data['status'] ?? 'pending') === 'pending';

        $rows = TimeOffRequest::query()->with(['professional.units', 'decider'])
            ->when($pending, fn ($q) => $q->where('status', TimeOffRequest::PENDING)->orderBy('start_date'),
                fn ($q) => $q->whereIn('status', [TimeOffRequest::APPROVED, TimeOffRequest::REJECTED])->orderByDesc('decided_at'))
            ->limit(100)->get()
            ->filter(fn (TimeOffRequest $r) => $this->professionals->canManage($r->professional));

        return response()->json(['data' => $rows->map(fn (TimeOffRequest $r) => $this->describe($r))->values()]);
    }

    public function approve(Request $request, string $timeOff): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:300']]);

        return response()->json(['data' => $this->describe($this->timeOff->approve($this->find($timeOff), $this->actor($request), $data['note'] ?? null))]);
    }

    public function reject(Request $request, string $timeOff): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:300']]);

        return response()->json(['data' => $this->describe($this->timeOff->reject($this->find($timeOff), $this->actor($request), $data['note'] ?? null))]);
    }

    private function find(string $id): TimeOffRequest
    {
        $this->authorizePermission(Permission::SchedulesManage);
        $request = TimeOffRequest::query()->with('professional.units')->find($id);
        if (! $request || ! $this->timeOff->canDecideFor($request->professional)) {
            throw new NotFoundHttpException;
        }

        return $request;
    }

    /** @return array<string, mixed> */
    private function describe(TimeOffRequest $r): array
    {
        $tz = TimeOffRequests::timezone($r->professional);
        $conflicts = $r->status === TimeOffRequest::PENDING
            ? OwnSchedule::appointmentsIn($r->professional_id,
                CarbonImmutable::parse($r->start_date->toDateString(), $tz),
                CarbonImmutable::parse($r->end_date->toDateString(), $tz)->addDay())->count()
            : 0;

        return OwnScheduleController::describeRequest($r, false) + [
            'professional' => ['id' => $r->professional->id, 'name' => $r->professional->display_name],
            'requested_at' => $r->created_at->toIso8601String(),
            'decided_by' => $r->decider?->name,
            'appointments_in_period' => $conflicts,
            'allowed_actions' => $r->status === TimeOffRequest::PENDING ? ['approve', 'reject'] : [],
        ];
    }

    private function actor(Request $request): string
    {
        /** @var User $user */
        $user = $request->user();

        return $user->id;
    }
}
