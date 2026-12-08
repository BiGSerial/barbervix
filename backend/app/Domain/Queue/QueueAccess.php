<?php

namespace App\Domain\Queue;

use App\Domain\Access\Permission;
use App\Domain\Agenda\AgendaAccess;
use App\Models\Appointment;
use App\Models\Unit;
use App\Models\Visit;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** Quem pode fazer o quê na fila (regras P1–P18 e tabela de permissões da 1.4). */
final class QueueAccess
{
    /** Antecedência máxima do check-in (P1). */
    public const EARLY_CHECKIN_MIN = 120;

    public function __construct(
        private readonly TenantContext $context,
        private readonly AgendaAccess $agenda,
    ) {}

    public function canView(Unit $unit): bool
    {
        return $this->context->can(Permission::QueueView) && $this->context->canAccessUnit($unit);
    }

    public function canManage(Unit $unit): bool
    {
        return $this->context->can(Permission::QueueManage) && $this->context->canAccessUnit($unit);
    }

    /** Pode chamar em nome deste profissional? Gerência: qualquer um da unidade; profissional: só si. */
    public function canCallFor(Unit $unit, string $professionalId): bool
    {
        if (! $this->context->can(Permission::QueueCall) || ! $this->context->canAccessUnit($unit)) {
            return false;
        }

        return $this->context->can(Permission::QueueManage) || $this->agenda->ownProfessionalId() === $professionalId;
    }

    public function ownProfessionalId(): ?string
    {
        return $this->agenda->ownProfessionalId();
    }

    /** @return list<string> */
    public function visitActions(Visit $visit): array
    {
        $unit = $visit->unit;
        $manage = $this->canManage($unit);
        $call = $visit->professional_id !== null && $this->canCallFor($unit, $visit->professional_id);
        $actions = [];
        switch ($visit->status) {
            case Visit::WAITING:
                if ($manage) {
                    $actions[] = 'reassign'; // 1.18b, R7
                    $actions[] = 'left';
                }
                break;
            case Visit::CALLED:
                if ($call) {
                    if ($visit->call_count < Visit::MAX_CALLS) {
                        $actions[] = 'recall';
                    }
                    $actions[] = 'start';
                }
                if ($call || $manage) {
                    $actions[] = 'missed';
                }
                if ($manage) {
                    $actions[] = 'left';
                }
                break;
            case Visit::IN_SERVICE:
                if ($call) {
                    $actions[] = 'finish';
                }
                break;
            case Visit::MISSED:
            case Visit::LEFT:
                if ($manage && $this->isToday($visit)) {
                    $actions[] = 'requeue';
                }
                break;
        }

        return $actions;
    }

    /**
     * Ações de presença no agendamento (P1, P17).
     *
     * @return list<string>
     */
    public function appointmentActions(Appointment $appointment, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        if ($appointment->status !== Appointment::SCHEDULED || $appointment->visit !== null || ! $this->canManage($appointment->unit)) {
            return [];
        }
        $start = CarbonImmutable::instance($appointment->starts_at);
        $end = CarbonImmutable::instance($appointment->ends_at);
        $actions = [];
        if ($now->greaterThanOrEqualTo($start->subMinutes(self::EARLY_CHECKIN_MIN)) && $now->lessThan($end)) {
            $actions[] = 'check_in';
        }
        if ($now->lessThan($end)) {
            $actions[] = 'check_in_link';
        }
        if ($now->greaterThanOrEqualTo($start->addMinutes($appointment->unit->late_tolerance_min))) {
            $actions[] = 'no_show';
        }

        return $actions;
    }

    private function isToday(Visit $visit): bool
    {
        $tz = $visit->unit->timezone;

        return CarbonImmutable::instance($visit->checked_in_at)->setTimezone($tz)->isSameDay(CarbonImmutable::now($tz));
    }
}
