<?php

namespace App\Actions\Agenda;

use App\Audit\AuditLogger;
use App\Domain\Agenda\AgendaAccess;
use App\Domain\Agenda\Availability;
use App\Domain\Agenda\ServiceSelection;
use App\Exceptions\BusinessRuleException;
use App\Models\Appointment;
use App\Models\Client;
use App\Models\Professional;
use App\Models\Unit;
use App\Support\Realtime;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Agendar, remarcar e cancelar (regras A1–A9). O horário é sempre recalculado aqui. */
final class BookAppointment
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
        private readonly AgendaAccess $access,
    ) {}

    /** @param  array<string, mixed>  $data  validado por AppointmentRequest */
    public function create(array $data, string $actorId): Appointment
    {
        $id = isset($data['id']) ? (string) $data['id'] : null;
        if ($id !== null && ($existing = Appointment::query()->find($id))) {
            // Idempotência (A5): a mesma pessoa repetindo o envio recebe o agendamento já criado.
            if ($existing->created_by !== $actorId) {
                throw new BusinessRuleException('duplicate_id', 'Identificador já utilizado.', 409);
            }

            return $existing->load(['unit', 'professional', 'client', 'items', 'visit']);
        }

        $unit = $this->unit((string) $data['unit_id']);
        $client = Client::query()->whereKey((string) $data['client_id'])->where('status', 'active')->first()
            ?? throw new BusinessRuleException('client_not_found', 'Cliente não encontrado.');
        $selection = ServiceSelection::resolve($unit, array_values(array_map('strval', (array) $data['service_ids'])));
        $minute = Availability::parseTime((string) $data['time']);
        $professionalId = isset($data['professional_id']) ? (string) $data['professional_id'] : null;

        return $this->persist(function () use ($unit, $selection, $data, $minute, $professionalId, $client, $actorId, $id) {
            [$professional, $items, $start, $end, $blocked] = $this->pick($unit, $selection, (string) $data['date'], $minute, $professionalId);
            $appointment = new Appointment([
                'unit_id' => $unit->id,
                'professional_id' => $professional->id,
                'client_id' => $client->id,
                'starts_at' => $start->utc(),
                'ends_at' => $end->utc(),
                'blocked_until' => $blocked->utc(),
                'estimated_total_cents' => array_sum(array_column($items, 'price_cents')),
                'note' => isset($data['note']) ? (trim((string) $data['note']) ?: null) : null,
                'created_by' => $actorId,
            ]);
            if ($id !== null) {
                $appointment->id = $id;
            }
            $appointment->save();
            foreach ($items as $i => $item) {
                $appointment->items()->create([
                    'service_id' => $item['service_id'], 'name' => $item['name'], 'price_cents' => $item['price_cents'],
                    'duration_min' => $item['duration_min'], 'buffer_min' => $item['buffer_min'], 'position' => $i,
                ]);
            }
            $appointment->load(['unit', 'professional', 'client', 'items', 'visit']);
            Realtime::changed($unit->id, 'agenda');
            $this->audit->record('appointment.created', $appointment, null, $this->describe($appointment), $unit->id);

            return $appointment;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function reschedule(Appointment $appointment, array $data): Appointment
    {
        if (! in_array('reschedule', $this->access->allowedActions($appointment), true)) {
            throw new BusinessRuleException('cannot_reschedule', 'Este agendamento não pode mais ser remarcado.', 409);
        }
        $unit = $appointment->unit;
        $selection = ServiceSelection::resolve($unit, array_values($appointment->items->pluck('service_id')->all()));
        $minute = Availability::parseTime((string) $data['time']);
        $professionalId = isset($data['professional_id']) ? (string) $data['professional_id'] : $appointment->professional_id;

        return $this->persist(function () use ($appointment, $unit, $selection, $data, $minute, $professionalId) {
            $before = $this->describe($appointment);
            [$professional, $items, $start, $end, $blocked] = $this->pick($unit, $selection, (string) $data['date'], $minute, $professionalId, $appointment->id);
            $appointment->fill([
                'professional_id' => $professional->id,
                'starts_at' => $start->utc(), 'ends_at' => $end->utc(), 'blocked_until' => $blocked->utc(),
            ])->save();
            // Durações podem mudar com o profissional; o preço congelado continua o mesmo.
            foreach ($appointment->items as $i => $row) {
                $row->update(['duration_min' => $items[$i]['duration_min'], 'buffer_min' => $items[$i]['buffer_min']]);
            }
            $appointment->load(['unit', 'professional', 'client', 'items', 'visit']);
            $after = $this->describe($appointment);
            $old = array_diff_assoc($before, $after);
            Realtime::changed($unit->id, 'agenda');
            $this->audit->record('appointment.rescheduled', $appointment, $old, array_intersect_key($after, $old), $unit->id);

            return $appointment;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function cancel(Appointment $appointment, array $data, string $actorId): Appointment
    {
        if (! in_array('cancel', $this->access->allowedActions($appointment), true)) {
            throw new BusinessRuleException('cannot_cancel', 'Este agendamento não pode mais ser cancelado.', 409);
        }

        return DB::transaction(function () use ($appointment, $data, $actorId) {
            $appointment->forceFill([
                'status' => Appointment::CANCELLED,
                'cancel_reason' => (string) $data['reason'],
                'cancel_note' => isset($data['note']) ? (trim((string) $data['note']) ?: null) : null,
                'cancelled_at' => now(),
                'cancelled_by' => $actorId,
            ])->save();
            Realtime::changed($appointment->unit_id, 'agenda');
            Realtime::changed($appointment->unit_id, 'queue');
            $this->audit->record('appointment.cancelled', $appointment,
                ['status' => Appointment::statusLabel(Appointment::SCHEDULED)],
                ['status' => Appointment::statusLabel(Appointment::CANCELLED), 'reason' => Appointment::CANCEL_REASONS[$appointment->cancel_reason] ?? ''],
                $appointment->unit_id);

            return $appointment;
        });
    }

    private function unit(string $id): Unit
    {
        $unit = $this->context->accessibleUnit($id);
        if (! $unit || ! $this->access->canManage($unit)) {
            throw new BusinessRuleException('unit_not_found', 'Unidade não encontrada ou fora do seu acesso.');
        }
        if ($unit->status !== 'active') {
            throw new BusinessRuleException('unit_inactive', 'Unidade desativada.');
        }

        return $unit;
    }

    /**
     * Escolhe o profissional (ou valida o informado) para o horário, recalculando a disponibilidade.
     *
     * @return array{0: Professional, 1: list<array{service_id: string, name: string, price_cents: int, duration_min: int, buffer_min: int}>, 2: CarbonImmutable, 3: CarbonImmutable, 4: CarbonImmutable}
     */
    private function pick(Unit $unit, ServiceSelection $selection, string $date, int $minute, ?string $professionalId, ?string $ignore = null): array
    {
        $day = Availability::forDay($unit, $date, $selection, $professionalId, $ignore);
        $candidates = array_values(array_filter($day['professionals'], fn ($p) => in_array($minute, $p['slots'], true)));
        if ($professionalId !== null && $day['professionals'] === []) {
            throw new BusinessRuleException('professional_not_found', 'Profissional não encontrado nesta unidade.');
        }
        if ($candidates === []) {
            throw new BusinessRuleException('slot_unavailable', 'Este horário não está mais livre. Escolha outro.', 409);
        }
        if (count($candidates) > 1) {
            // Regra D5: quem tem menos agendamentos no dia (desempate pelo nome, já ordenado).
            $start = Availability::dayStart($unit, $date);
            $counts = Appointment::query()->where('status', Appointment::SCHEDULED)
                ->whereIn('professional_id', array_map(fn ($c) => $c['professional']->id, $candidates))
                ->where('starts_at', '>=', $start)->where('starts_at', '<', $start->addDay())
                ->selectRaw('professional_id, count(*) as total')->groupBy('professional_id')->pluck('total', 'professional_id');
            usort($candidates, fn ($a, $b) => ((int) ($counts[$a['professional']->id] ?? 0)) <=> ((int) ($counts[$b['professional']->id] ?? 0)));
        }
        $chosen = $candidates[0];
        $start = Availability::dayStart($unit, $date)->addMinutes($minute);
        $end = $start->addMinutes($chosen['duration_min']);

        return [$chosen['professional'], $chosen['items'], $start, $end, $end->addMinutes($chosen['buffer_min'])];
    }

    /**
     * @param  \Closure(): Appointment  $work
     */
    private function persist(\Closure $work): Appointment
    {
        try {
            return DB::transaction($work);
        } catch (QueryException $e) {
            // 23P01 = exclusion_violation: outra recepção reservou o mesmo horário (A3).
            if ($e->getCode() === '23P01') {
                throw new BusinessRuleException('slot_unavailable', 'Este horário acabou de ser reservado. Escolha outro.', 409);
            }
            throw $e;
        }
    }

    /** @return array<string, string> */
    private function describe(Appointment $a): array
    {
        $tz = $a->unit->timezone;

        return [
            'client' => $a->client->name,
            'professional' => $a->professional->display_name,
            'starts_at' => CarbonImmutable::instance($a->starts_at)->setTimezone($tz)->format('d/m/Y H:i'),
            'services' => $a->items->pluck('name')->implode(', '),
        ];
    }
}
