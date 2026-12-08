<?php

namespace App\Http\Resources;

use App\Domain\Queue\QueueAccess;
use App\Domain\Tabs\TabAccess;
use App\Models\Service;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Visit */
final class VisitResource extends JsonResource
{
    /** Posição na fila (preenchida pelo quadro da fila). */
    public ?int $position = null;

    /**
     * Com quem e quando (plano da fila, 1.18), preenchido pelo quadro da fila.
     *
     * @var array<string, mixed>|null
     */
    public ?array $plan = null;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $tz = $this->unit->timezone;
        $now = CarbonImmutable::now();
        $checkedIn = CarbonImmutable::instance($this->checked_in_at)->setTimezone($tz);
        $appointment = $this->appointment;
        $services = $appointment
            ? $appointment->items->pluck('name')->all()
            : ($this->service_ids ? Service::query()->whereKey($this->service_ids)->orderBy('name')->pluck('name')->all() : []);

        return [
            'id' => $this->id,
            'position' => $this->position,
            'plan' => $this->plan,
            'name' => $this->personName(),
            'public_name' => $this->publicName(),
            'status' => $this->status,
            'status_label' => Visit::statusLabel($this->status),
            'kind' => $appointment ? 'appointment' : 'walk_in',
            'kind_label' => $appointment ? 'Agendado '.CarbonImmutable::instance($appointment->starts_at)->setTimezone($tz)->format('H:i') : 'Encaixe',
            'method_label' => ['reception' => 'Check-in na recepção', 'link' => 'Check-in pelo link', 'walk_in' => 'Encaixe'][$this->check_in_method] ?? null,
            'late' => $this->late,
            // 1.18b, R6: situação da prioridade, para a tela só exibir.
            'priority' => $this->priority_at !== null,
            'priority_label' => match (true) {
                $this->priority_at !== null && $appointment !== null => 'Prioridade do agendamento',
                $this->priority_at !== null => 'Prioridade dada pela recepção',
                $appointment !== null => 'Chegou depois do prazo · fim da fila',
                default => null,
            },
            'services' => $services,
            'preferred_professional' => $this->preferredProfessional ? ['id' => $this->preferredProfessional->id, 'name' => $this->preferredProfessional->display_name] : null,
            'professional' => $this->professional ? ['id' => $this->professional->id, 'name' => $this->professional->display_name] : null,
            'station' => $this->station ? ['id' => $this->station->id, 'name' => $this->station->name] : null,
            'checked_in_time' => $checkedIn->format('H:i'),
            'waiting_min' => $this->status === Visit::WAITING ? (int) $checkedIn->diffInMinutes($now) : null,
            'called_time' => $this->called_at ? CarbonImmutable::instance($this->called_at)->setTimezone($tz)->format('H:i') : null,
            'call_count' => $this->call_count,
            'display_name' => $this->display_name,
            'second_call' => $this->missed_count > 0, // 1.12, N6
            'tab' => $this->relationLoaded('tab') && $this->tab
                ? ['id' => $this->tab->id, 'label' => '#'.$this->tab->number, 'status' => $this->tab->status]
                : null,
            'allowed_actions' => app(QueueAccess::class)->visitActions($this->resource),
            // Abrir a comanda antes do atendimento (1.6, M3), ex.: para vender um produto a quem espera.
            'can_open_tab' => $this->relationLoaded('tab') && $this->tab === null
                && in_array($this->status, [Visit::WAITING, Visit::CALLED, Visit::IN_SERVICE], true)
                && app(TabAccess::class)->canManage($this->unit),
        ];
    }
}
