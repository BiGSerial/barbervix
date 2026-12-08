<?php

namespace App\Actions\Queue;

use App\Actions\Tabs\ManageTab;
use App\Audit\AuditLogger;
use App\Domain\Agenda\Availability;
use App\Domain\Agenda\ProfessionalDay;
use App\Domain\Queue\DayStation;
use App\Domain\Queue\DisplayName;
use App\Domain\Queue\QueueAccess;
use App\Domain\Queue\QueueClosures;
use App\Domain\Queue\QueueOrder;
use App\Domain\Queue\QueuePlanner;
use App\Exceptions\BusinessRuleException;
use App\Models\Appointment;
use App\Models\Client;
use App\Models\Professional;
use App\Models\Station;
use App\Models\Unit;
use App\Models\Visit;
use App\Support\Realtime;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Presença e fila (regras P1–P18 da 1.4). */
final class ManageQueue
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly QueueAccess $access,
        private readonly ManageTab $tabs,
        private readonly SetDayStation $dayStation,
    ) {}

    /** Check-in de agendamento (recepção ou link). Idempotente (P1). */
    public function checkIn(Appointment $appointment, string $method, ?string $actorId, ?string $visitId = null, ?string $displayName = null): Visit
    {
        $displayName = DisplayName::clean($displayName); // 1.12, N2

        return DB::transaction(function () use ($appointment, $method, $actorId, $visitId, $displayName) {
            $locked = Appointment::query()->with(['unit', 'visit', 'client'])->whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            if ($locked->visit !== null) {
                return $locked->visit;
            }
            if ($locked->status !== Appointment::SCHEDULED) {
                throw new BusinessRuleException('appointment_not_scheduled', 'Este agendamento não está mais ativo ('.mb_strtolower(Appointment::statusLabel($locked->status)).').', 409);
            }
            $now = CarbonImmutable::now();
            $start = CarbonImmutable::instance($locked->starts_at);
            if ($now->lessThan($start->subMinutes(QueueAccess::EARLY_CHECKIN_MIN))) {
                throw new BusinessRuleException('too_early', 'O check-in abre 2 horas antes do horário.', 409);
            }
            if ($now->greaterThanOrEqualTo(CarbonImmutable::instance($locked->ends_at))) {
                throw new BusinessRuleException('too_late', 'O horário deste agendamento já terminou. Fale com a recepção.', 409);
            }
            $visit = new Visit([
                'unit_id' => $locked->unit_id,
                'appointment_id' => $locked->id,
                'client_id' => $locked->client_id,
                'display_name' => $displayName,
                'preferred_professional_id' => $locked->professional_id,
                'check_in_method' => $method,
                'late' => $now->greaterThan($start->addMinutes($locked->unit->late_tolerance_min)),
                'checked_in_at' => $now,
                // Prioridade decidida uma vez, no check-in (1.18b, R1): no prazo vale o horário marcado.
                'priority_at' => $now->lessThanOrEqualTo($start->addMinutes($locked->unit->checkin_deadline_min)) ? $start : null,
                'created_by' => $actorId,
            ]);
            if ($visitId !== null) {
                $visit->id = $visitId; // id gerado no aparelho de contingência (1.9)
            }
            $visit->save();
            if ($method === 'link' && $displayName !== null && $locked->client->display_name !== $displayName) {
                // O cliente escolheu pelo link: fica salvo no cadastro para as próximas vezes (1.12, N2).
                $old = $locked->client->display_name;
                $locked->client->forceFill(['display_name' => $displayName])->save();
                $this->audit->record('client.updated', $locked->client, ['display_name' => $old], ['display_name' => $displayName, 'method' => 'Link do cliente'], $locked->unit_id, null, $actorId);
            }
            // Sem coordenadas: só método, horário e atraso (P3).
            Realtime::changed($locked->unit_id, 'queue');
            Realtime::changed($locked->unit_id, 'agenda');
            $this->audit->record('visit.checked_in', $visit, null, ['method' => $method === 'link' ? 'Link do cliente' : 'Recepção', 'late' => $visit->late ? 'Sim' : 'Não', 'priority' => $visit->priority_at !== null ? 'Sim' : 'Não'], $locked->unit_id, null, $actorId);

            return $visit;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function walkIn(Unit $unit, array $data, string $actorId): Visit
    {
        if (! empty($data['id'])) {
            $existing = Visit::query()->whereKey((string) $data['id'])->first();
            if ($existing !== null) {
                return $existing; // repetição do mesmo encaixe (1.9)
            }
        }
        $client = null;
        if (! empty($data['client_id'])) {
            $client = Client::query()->whereKey((string) $data['client_id'])->where('status', 'active')->first()
                ?? throw new BusinessRuleException('client_not_found', 'Cliente não encontrado.');
        }
        $name = trim((string) ($data['name'] ?? ''));
        if ($client === null && $name === '') {
            throw new BusinessRuleException('name_required', 'Informe o cliente ou ao menos um nome.', 422, ['name' => ['Informe o nome.']]);
        }
        $displayName = DisplayName::clean(isset($data['display_name']) ? (string) $data['display_name'] : null); // 1.12, N2
        $professional = null;
        if (! empty($data['professional_id'])) {
            $professional = $this->professionalOf($unit, (string) $data['professional_id']);
        }
        $this->assertQueueOpen($unit, $professional);

        return DB::transaction(function () use ($unit, $client, $name, $professional, $data, $actorId, $displayName) {
            $visit = new Visit([
                'unit_id' => $unit->id,
                'client_id' => $client?->id,
                'walk_in_name' => $client ? null : $name,
                'display_name' => $displayName,
                'service_ids' => array_values(array_map('strval', (array) ($data['service_ids'] ?? []))) ?: null,
                'preferred_professional_id' => $professional?->id,
                'check_in_method' => 'walk_in',
                'checked_in_at' => now(),
                'created_by' => $actorId,
            ]);
            if (! empty($data['id'])) {
                $visit->id = (string) $data['id'];
            }
            $visit->save();
            Realtime::changed($unit->id, 'queue');
            $this->audit->record('visit.walk_in', $visit, null, array_filter(['professional' => $professional?->display_name]), $unit->id);

            return $visit;
        });
    }

    /** Chamar o próximo (P7–P11), com trava e idempotência. */
    public function callNext(Unit $unit, string $professionalId, ?string $stationId, string $requestId): Visit
    {
        $repeat = Visit::query()->where('call_request_id', $requestId)->first();
        if ($repeat !== null) {
            return $repeat;
        }
        $professional = $this->professionalOf($unit, $professionalId);
        // Com cadeira: ela vira a cadeira do dia. Sem: a do dia ou a última de hoje (1.13, D5).
        $station = $stationId === null
            ? (DayStation::current($unit, $professional->id) ?? $this->lastStationOf($unit, $professional->id))
            : $this->dayStation->handle($unit, $professional->id, $stationId, auth()->id() === null ? null : (string) auth()->id());

        try {
            return DB::transaction(function () use ($unit, $professional, $station, $requestId) {
                if (Visit::query()->where('professional_id', $professional->id)->whereIn('status', [Visit::CALLED, Visit::IN_SERVICE])->exists()) {
                    throw new BusinessRuleException('already_calling', 'Termine, inicie ou marque como ausente quem você já chamou.', 409);
                }
                // Plano refeito agora, com quem chama livre (1.18, F13).
                $id = QueueOrder::lockFirst(QueuePlanner::build($unit, $professional->id)->callOrderFor($professional->id));
                if ($id === null) {
                    throw new BusinessRuleException('queue_empty', 'Ninguém aguardando para você agora.', 409);
                }
                $visit = Visit::query()->whereKey($id)->firstOrFail();
                $visit->forceFill([
                    'status' => Visit::CALLED, 'professional_id' => $professional->id, 'station_id' => $station?->id,
                    'called_at' => now(), 'call_count' => 1, 'call_request_id' => $requestId,
                ])->save();
                Realtime::changed($unit->id, 'queue');
                $this->audit->record('visit.called', $visit, null, array_filter(['professional' => $professional->display_name, 'station_id' => $station?->name]), $unit->id);

                return $visit;
            });
        } catch (UniqueConstraintViolationException) {
            // Dois pedidos simultâneos do mesmo profissional: o índice único segura o segundo.
            throw new BusinessRuleException('already_calling', 'Termine, inicie ou marque como ausente quem você já chamou.', 409);
        }
    }

    /**
     * Chamar uma pessoa escolhida (contingência, 1.9): o servidor confere se ela ainda aguarda na
     * unidade e se o profissional está livre. Idempotente pelo pedido.
     */
    public function callVisit(Visit $visit, string $professionalId, string $requestId): Visit
    {
        $repeat = Visit::query()->where('call_request_id', $requestId)->first();
        if ($repeat !== null) {
            return $repeat;
        }
        $professional = $this->professionalOf($visit->unit, $professionalId);
        try {
            return DB::transaction(function () use ($visit, $professional, $requestId) {
                $locked = Visit::query()->whereKey($visit->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== Visit::WAITING) {
                    throw new BusinessRuleException('not_waiting', 'Esta pessoa não está mais aguardando ('.mb_strtolower(Visit::statusLabel($locked->status)).').', 409);
                }
                if (Visit::query()->where('professional_id', $professional->id)->whereIn('status', [Visit::CALLED, Visit::IN_SERVICE])->exists()) {
                    throw new BusinessRuleException('already_calling', 'O profissional já está com outro cliente.', 409);
                }
                $locked->forceFill(['status' => Visit::CALLED, 'professional_id' => $professional->id, 'called_at' => now(), 'call_count' => 1, 'call_request_id' => $requestId])->save();
                Realtime::changed($locked->unit_id, 'queue');
                $this->audit->record('visit.called', $locked, null, ['professional' => $professional->display_name], $locked->unit_id);

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            throw new BusinessRuleException('already_calling', 'O profissional já está com outro cliente.', 409);
        }
    }

    /** Rechamar, ausente, voltar à fila, desistiu, iniciar, finalizar (P12–P15). */
    public function transition(Visit $visit, string $action): Visit
    {
        if (! in_array($action, $this->access->visitActions($visit), true)) {
            throw new BusinessRuleException('invalid_transition', 'Esta ação não é possível agora ('.mb_strtolower(Visit::statusLabel($visit->status)).').', 409);
        }

        return DB::transaction(function () use ($visit, $action) {
            $before = Visit::statusLabel($visit->status);
            match ($action) {
                'recall' => $visit->forceFill(['call_count' => $visit->call_count + 1, 'called_at' => now()]),
                // 1ª ausência: volta para a fila na mesma posição; 2ª: sai da fila (1.12, N4–N5).
                'missed' => $visit->missed_count === 0
                    ? $visit->forceFill([
                        'status' => Visit::WAITING, 'professional_id' => null, 'station_id' => null, 'called_at' => null,
                        'call_count' => 0, 'call_request_id' => null, 'missed_count' => 1,
                    ])
                    : $visit->forceFill(['status' => Visit::MISSED]),
                'left' => $visit->forceFill(['status' => Visit::LEFT]),
                'requeue' => $visit->forceFill([
                    'status' => Visit::WAITING, 'checked_in_at' => now(), 'priority_at' => null, 'professional_id' => null, 'station_id' => null,
                    'called_at' => null, 'call_count' => 0, 'call_request_id' => null, 'missed_count' => 0,
                ]),
                'start' => $visit->forceFill(['status' => Visit::IN_SERVICE, 'started_at' => now()]),
                'finish' => $visit->forceFill(['status' => Visit::DONE, 'finished_at' => now()]),
                default => throw new BusinessRuleException('invalid_transition', 'Ação desconhecida.'),
            };
            $visit->save();
            if ($action === 'start') {
                $this->tabs->openFor($visit); // comanda nasce com o atendimento (1.6, M1)
            }
            if ($action === 'finish') {
                $this->tabs->closeOnFinish($visit); // M15
            }
            if ($action === 'finish' && $visit->appointment_id !== null) {
                Appointment::query()->whereKey($visit->appointment_id)->where('status', Appointment::SCHEDULED)->update(['status' => Appointment::COMPLETED]);
            }
            Realtime::changed($visit->unit_id, 'queue');
            if ($action === 'finish') {
                Realtime::changed($visit->unit_id, 'agenda');
            }
            $event = ['recall' => 'visit.recalled', 'missed' => $visit->status === Visit::WAITING ? 'visit.missed_requeued' : 'visit.missed', 'left' => 'visit.left', 'requeue' => 'visit.requeued', 'start' => 'visit.started', 'finish' => 'visit.finished'][$action];
            $this->audit->record($event, $visit, ['status' => $before], ['status' => Visit::statusLabel($visit->status)] + ($action === 'recall' ? ['calls' => $visit->call_count] : []), $visit->unit_id);

            return $visit;
        });
    }

    /**
     * Remanejar quem aguarda (1.18b, R7–R10): outro barbeiro ou sem preferência, e dar ou tirar a prioridade.
     */
    public function reassign(Visit $visit, ?string $professionalId, bool $priority): Visit
    {
        if (! in_array('reassign', $this->access->visitActions($visit), true)) {
            throw new BusinessRuleException('invalid_transition', 'Só dá para remanejar quem está aguardando.', 409);
        }
        $unit = $visit->unit;
        $target = $professionalId === null ? null : $this->professionalOf($unit, $professionalId);
        if ($target !== null && $target->id !== $visit->preferred_professional_id && QueueClosures::today($unit)->professionalClosed($target->id)) {
            throw new BusinessRuleException('professional_queue_closed', "{$target->display_name} encerrou a fila por hoje. Escolha outro barbeiro ou sem preferência.", 409);
        }

        return DB::transaction(function () use ($visit, $target, $priority) {
            $locked = Visit::query()->with(['preferredProfessional', 'appointment'])->whereKey($visit->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== Visit::WAITING) {
                throw new BusinessRuleException('invalid_transition', 'Só dá para remanejar quem está aguardando.', 409);
            }
            $before = ['professional' => $locked->preferredProfessional->display_name ?? 'Sem preferência', 'priority' => $locked->priority_at !== null ? 'Sim' : 'Não'];
            $priorityAt = match (true) {
                ! $priority => null,
                $locked->priority_at !== null => $locked->priority_at,
                $locked->appointment !== null => $locked->appointment->starts_at, // R9: volta ao horário marcado
                default => now(),
            };
            $locked->forceFill(['preferred_professional_id' => $target?->id, 'priority_at' => $priorityAt])->save();
            $after = ['professional' => $target->display_name ?? 'Sem preferência', 'priority' => $priorityAt !== null ? 'Sim' : 'Não'];
            if ($before !== $after) {
                Realtime::changed($locked->unit_id, 'queue');
                $this->audit->record('visit.reassigned', $locked, $before, $after, $locked->unit_id);
            }

            return $locked;
        });
    }

    /** Não compareceu (P17): libera o horário. */
    public function markNoShow(Appointment $appointment): Appointment
    {
        if (! in_array('no_show', $this->access->appointmentActions($appointment), true)) {
            throw new BusinessRuleException('too_early_for_no_show', 'Só dá para marcar depois da tolerância de atraso da unidade ('.$appointment->unit->late_tolerance_min.' min), e se o cliente não fez check-in.', 409);
        }

        return DB::transaction(function () use ($appointment) {
            $appointment->forceFill(['status' => Appointment::NO_SHOW])->save();
            Realtime::changed($appointment->unit_id, 'agenda');
            Realtime::changed($appointment->unit_id, 'queue');
            $this->audit->record('appointment.no_show', $appointment, ['status' => Appointment::statusLabel(Appointment::SCHEDULED)], ['status' => Appointment::statusLabel(Appointment::NO_SHOW)], $appointment->unit_id);

            return $appointment;
        });
    }

    /** Encaixe com a fila encerrada (1.18, F1–F3). */
    private function assertQueueOpen(Unit $unit, ?Professional $professional): void
    {
        $closures = QueueClosures::today($unit);
        if ($closures->unitClosed()) {
            throw new BusinessRuleException('queue_closed', 'A fila desta unidade foi encerrada hoje. Quem já está na fila continua sendo atendido.', 409);
        }
        if ($professional !== null) {
            if ($closures->professionalClosed($professional->id)) {
                throw new BusinessRuleException('professional_queue_closed', "{$professional->display_name} encerrou a fila por hoje. Escolha outro barbeiro ou sem preferência.", 409);
            }

            return;
        }
        $dayStart = CarbonImmutable::now()->setTimezone($unit->timezone)->startOfDay();
        $minute = ProfessionalDay::minute($dayStart, CarbonImmutable::now());
        foreach (Availability::professionalsOf($unit) as $pro) {
            if ($closures->professionalClosed($pro->id)) {
                continue;
            }
            $work = ProfessionalDay::load($pro, $unit, $dayStart)->work;
            if (collect($work)->contains(fn (array $range) => $range[1] > $minute)) {
                return;
            }
        }
        throw new BusinessRuleException('queue_closed', 'Nenhum barbeiro está recebendo clientes agora.', 409);
    }

    private function professionalOf(Unit $unit, string $id): Professional
    {
        return Professional::query()->whereKey($id)->where('status', Professional::STATUS_ACTIVE)
            ->whereHas('units', fn ($q) => $q->where('units.id', $unit->id))->first()
            ?? throw new BusinessRuleException('professional_not_found', 'Profissional não encontrado nesta unidade.');
    }

    /** Sem cadeira informada: a última usada pelo profissional hoje, se ainda estiver em uso (1.12, N7). */
    private function lastStationOf(Unit $unit, string $professionalId): ?Station
    {
        $dayStart = CarbonImmutable::now()->setTimezone($unit->timezone)->startOfDay();
        $id = Visit::query()->where('unit_id', $unit->id)->where('professional_id', $professionalId)
            ->whereNotNull('station_id')->where('called_at', '>=', $dayStart)->orderByDesc('called_at')->value('station_id');

        return $id === null ? null : Station::query()->whereKey($id)->where('unit_id', $unit->id)->where('status', 'active')->first();
    }
}
