<?php

namespace App\Actions\Schedules;

use App\Actions\Professionals\SaveProfessional;
use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
use App\Exceptions\BusinessRuleException;
use App\Models\Professional;
use App\Models\TimeBlock;
use App\Models\TimeOffRequest;
use App\Support\Realtime;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Pedidos de folga e férias (1.19, H12–H17). A observação nunca vai para a auditoria (seção 5).
 */
final class TimeOffRequests
{
    public const DAYS_AHEAD = 366;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
        private readonly SaveProfessional $professionals,
    ) {}

    /** @param  array{kind: string, start_date: string, end_date: string, note?: string|null}  $data */
    public function request(Professional $professional, array $data, string $actorId): TimeOffRequest
    {
        $tz = self::timezone($professional);
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $data['start_date'], $tz);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $data['end_date'], $tz);
        if (! $start || ! $end) {
            throw new BusinessRuleException('invalid_date', 'Data inválida.', 422);
        }
        $today = CarbonImmutable::now()->setTimezone($tz)->startOfDay();
        if ($start->lessThan($today)) {
            throw new BusinessRuleException('past_period', 'A folga precisa começar hoje ou depois.', 422);
        }
        if ($end->lessThan($start)) {
            throw new BusinessRuleException('invalid_period', 'O último dia não pode vir antes do primeiro.', 422);
        }
        if ($end->greaterThan($today->addDays(self::DAYS_AHEAD))) {
            throw new BusinessRuleException('too_far', 'Dá para pedir até um ano à frente.', 422);
        }
        $overlap = TimeOffRequest::query()->where('professional_id', $professional->id)->where('status', TimeOffRequest::PENDING)
            ->where('start_date', '<=', $end->toDateString())->where('end_date', '>=', $start->toDateString())->exists();
        if ($overlap) {
            throw new BusinessRuleException('overlaps_request', 'Você já tem um pedido aguardando aprovação nesse período.', 422);
        }
        $note = isset($data['note']) ? (trim((string) $data['note']) ?: null) : null;

        // H14: quem pode aprovar (dono, gerente que atende) tem o pedido aprovado na hora.
        $autoApprove = $this->canDecideFor($professional);
        if ($autoApprove) {
            OwnSchedule::assertNoAppointments($professional, $start, $end->addDay());
        }

        return DB::transaction(function () use ($professional, $data, $start, $end, $note, $actorId, $autoApprove) {
            $request = TimeOffRequest::create([
                'professional_id' => $professional->id, 'kind' => $data['kind'],
                'start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'note' => $note, 'requested_by' => $actorId,
            ]);
            $this->audit->record('time_off.requested', $request, null, $this->describe($request, $professional));
            if ($autoApprove) {
                $this->approveLocked($request, $professional, $actorId, null);
            }

            return $request->refresh();
        });
    }

    public function cancel(Professional $professional, string $requestId): TimeOffRequest
    {
        return DB::transaction(function () use ($professional, $requestId) {
            $request = TimeOffRequest::query()->whereKey($requestId)->where('professional_id', $professional->id)->lockForUpdate()->first()
                ?? throw new BusinessRuleException('request_not_found', 'Pedido não encontrado.', 404);
            if ($request->status !== TimeOffRequest::PENDING) {
                throw new BusinessRuleException('request_not_pending', 'Este pedido já foi decidido. Fale com a gerência.', 409);
            }
            $request->forceFill(['status' => TimeOffRequest::CANCELLED])->save();
            $this->audit->record('time_off.cancelled', $request, null, $this->describe($request, $professional));

            return $request;
        });
    }

    public function approve(TimeOffRequest $request, string $actorId, ?string $note): TimeOffRequest
    {
        $professional = $request->professional;
        $tz = self::timezone($professional);
        OwnSchedule::assertNoAppointments($professional,
            CarbonImmutable::parse($request->start_date->toDateString(), $tz),
            CarbonImmutable::parse($request->end_date->toDateString(), $tz)->addDay());

        return DB::transaction(function () use ($request, $professional, $actorId, $note) {
            $locked = $this->lockPending($request);
            $this->approveLocked($locked, $professional, $actorId, $note);

            return $locked->refresh();
        });
    }

    public function reject(TimeOffRequest $request, string $actorId, ?string $note): TimeOffRequest
    {
        return DB::transaction(function () use ($request, $actorId, $note) {
            $locked = $this->lockPending($request);
            $locked->forceFill(['status' => TimeOffRequest::REJECTED, 'decided_by' => $actorId, 'decided_at' => now(), 'decision_note' => $note])->save();
            $this->audit->record('time_off.rejected', $locked, null, $this->describe($locked, $request->professional));

            return $locked;
        });
    }

    /** H13: quem tem schedules.manage e alcança o profissional. */
    public function canDecideFor(Professional $professional): bool
    {
        return $this->context->can(Permission::SchedulesManage) && $this->professionals->canManage($professional);
    }

    public static function timezone(Professional $professional): string
    {
        return $professional->units()->orderBy('name')->value('timezone') ?? 'America/Sao_Paulo';
    }

    public static function periodLabel(TimeOffRequest $r): string
    {
        $s = CarbonImmutable::parse($r->start_date->toDateString());
        $e = CarbonImmutable::parse($r->end_date->toDateString());
        if ($s->equalTo($e)) {
            return ucfirst($s->translatedFormat('D, d/m/Y'));
        }

        return $s->format('d/m').' a '.$e->format('d/m/Y').' ('.((int) $s->diffInDays($e) + 1).' dias)';
    }

    private function approveLocked(TimeOffRequest $request, Professional $professional, string $actorId, ?string $note): void
    {
        $tz = self::timezone($professional);
        $block = TimeBlock::create([
            'kind' => $request->kind, 'professional_id' => $professional->id, 'all_day' => true,
            'starts_at' => CarbonImmutable::parse($request->start_date->toDateString(), $tz)->utc(),
            'ends_at' => CarbonImmutable::parse($request->end_date->toDateString(), $tz)->addDay()->utc(),
            'note' => null, // a observação do pedido não vai para a agenda (seção 5)
            'created_by' => $actorId, 'source' => 'time_off',
        ]);
        $request->forceFill([
            'status' => TimeOffRequest::APPROVED, 'decided_by' => $actorId, 'decided_at' => now(),
            'decision_note' => $note, 'time_block_id' => $block->id,
        ])->save();
        $this->audit->record('time_off.approved', $request, null, $this->describe($request, $professional));
        foreach ($professional->units()->pluck('units.id') as $unitId) {
            Realtime::changed($unitId, 'agenda');
        }
    }

    private function lockPending(TimeOffRequest $request): TimeOffRequest
    {
        $locked = TimeOffRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== TimeOffRequest::PENDING) {
            throw new BusinessRuleException('request_not_pending', 'Este pedido já foi decidido.', 409);
        }

        return $locked;
    }

    /** Só tipo, período e profissional: sem a observação (H17). */
    /** @return array<string, mixed> */
    private function describe(TimeOffRequest $r, Professional $professional): array
    {
        return ['kind' => TimeBlock::label($r->kind), 'period' => self::periodLabel($r), 'professional' => $professional->display_name, 'status' => TimeOffRequest::statusLabel($r->status)];
    }
}
