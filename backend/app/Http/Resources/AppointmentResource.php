<?php

namespace App\Http\Resources;

use App\Domain\Agenda\AgendaAccess;
use App\Domain\Queue\QueueAccess;
use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\Visit;
use App\Support\Contact\Phone;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Appointment */
final class AppointmentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $access = app(AgendaAccess::class);
        $tz = $this->unit->timezone;
        $start = CarbonImmutable::instance($this->starts_at)->setTimezone($tz);
        $end = CarbonImmutable::instance($this->ends_at)->setTimezone($tz);
        $contacts = $access->canSeeContacts();

        return [
            'id' => $this->id,
            'unit' => ['id' => $this->unit->id, 'name' => $this->unit->name],
            'professional' => ['id' => $this->professional->id, 'name' => $this->professional->display_name],
            'client' => [
                'id' => $this->client->id,
                'name' => $this->client->name,
                'phone_label' => $contacts && $this->client->phone ? Phone::format($this->client->phone) : null,
            ],
            'starts_at' => $this->starts_at->toIso8601String(),
            'ends_at' => $this->ends_at->toIso8601String(),
            'date' => $start->toDateString(),
            'time' => $start->format('H:i'),
            'when_label' => ucfirst($start->translatedFormat('l, d/m')).' · '.$start->format('H:i').'–'.$end->format('H:i'),
            'duration_min' => (int) $start->diffInMinutes($end),
            'status' => $this->status,
            'status_label' => Appointment::statusLabel($this->status),
            'services' => $this->items->map(fn (AppointmentService $i) => [
                'service_id' => $i->service_id,
                'name' => $i->name,
                'duration_min' => $i->duration_min,
                'price_label' => Money::format($i->price_cents),
            ])->values(),
            'estimated_total_cents' => $this->estimated_total_cents,
            'estimated_total_label' => Money::format($this->estimated_total_cents),
            'note' => $this->note,
            'cancellation' => $this->status === Appointment::CANCELLED ? [
                'reason_label' => Appointment::CANCEL_REASONS[$this->cancel_reason ?? ''] ?? null,
                'note' => $this->cancel_note,
            ] : null,
            'presence' => $this->presence(),
            'allowed_actions' => [...$access->allowedActions($this->resource), ...app(QueueAccess::class)->appointmentActions($this->resource)],
        ];
    }

    /**
     * Presença (separada da situação do agendamento).
     *
     * @return array<string, mixed>
     */
    private function presence(): array
    {
        $visit = $this->visit;
        if ($visit !== null) {
            return ['status' => $visit->status, 'label' => $visit->status === Visit::WAITING ? 'Presente' : Visit::statusLabel($visit->status), 'late' => $visit->late];
        }

        return ['status' => null, 'label' => $this->status === Appointment::SCHEDULED ? 'Ainda não chegou' : null, 'late' => false];
    }
}
