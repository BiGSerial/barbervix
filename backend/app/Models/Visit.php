<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Passagem do cliente pela unidade (presença). Independe da situação do agendamento.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $unit_id
 * @property string|null $appointment_id
 * @property string|null $client_id
 * @property string|null $walk_in_name
 * @property list<string>|null $service_ids
 * @property string|null $preferred_professional_id
 * @property string|null $professional_id
 * @property string|null $station_id
 * @property string $status
 * @property string $check_in_method
 * @property bool $late
 * @property Carbon $checked_in_at
 * @property Carbon|null $priority_at
 * @property Carbon|null $called_at
 * @property int $call_count
 * @property string|null $display_name
 * @property int $missed_count
 * @property string|null $call_request_id
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property string|null $created_by
 * @property-read Unit $unit
 * @property-read Appointment|null $appointment
 * @property-read Client|null $client
 * @property-read Professional|null $preferredProfessional
 * @property-read Professional|null $professional
 * @property-read Station|null $station
 */
class Visit extends Model
{
    use BelongsToOrganization, HasUuids;

    public const WAITING = 'waiting';

    public const CALLED = 'called';

    public const IN_SERVICE = 'in_service';

    public const DONE = 'done';

    public const MISSED = 'missed';

    public const LEFT = 'left';

    public const MAX_CALLS = 3;

    protected $fillable = [
        'unit_id', 'appointment_id', 'client_id', 'walk_in_name', 'display_name', 'service_ids', 'preferred_professional_id',
        'status', 'check_in_method', 'late', 'checked_in_at', 'priority_at', 'created_by',
    ];

    protected $attributes = ['status' => self::WAITING, 'call_count' => 0, 'missed_count' => 0, 'late' => false];

    protected function casts(): array
    {
        return [
            'service_ids' => 'array', 'late' => 'boolean', 'call_count' => 'integer', 'missed_count' => 'integer',
            'checked_in_at' => 'datetime', 'priority_at' => 'datetime', 'called_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime',
        ];
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::WAITING => 'Aguardando',
            self::CALLED => 'Chamado',
            self::IN_SERVICE => 'Em atendimento',
            self::DONE => 'Atendido',
            self::MISSED => 'Ausente',
            self::LEFT => 'Desistiu',
            default => $status,
        };
    }

    /** Nome completo (uso interno da equipe). */
    public function personName(): string
    {
        return $this->client->name ?? $this->appointment?->client->name ?? (string) $this->walk_in_name;
    }

    /**
     * Nome chamado no painel: o nome de exibição escolhido (passagem, depois cadastro — 1.12, N3) ou o
     * formato da unidade: "João S.", "João" ou "J. S." (regra T2 da 1.5).
     */
    /** Cliente com foto autorizada para o painel (1.35, CF1), ou nulo. */
    public function photoClient(): ?Client
    {
        $client = $this->client_id !== null ? $this->client : ($this->appointment_id !== null ? $this->appointment?->client : null);

        return $client !== null && $client->photo_path !== null && $client->photo_consent_at !== null ? $client : null;
    }

    /** Iniciais do nome mostrado no painel (até duas letras). */
    public function publicInitials(string $format = 'first_initial'): string
    {
        $parts = array_values(array_filter(preg_split('/\s+/', trim((string) preg_replace('/[^\p{L}\s]/u', ' ', $this->publicName($format)))) ?: []));
        $first = mb_substr($parts[0] ?? '?', 0, 1);
        $last = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';

        return mb_strtoupper($first.$last);
    }

    public function publicName(string $format = 'first_initial'): string
    {
        $client = $this->client_id !== null ? $this->client : ($this->appointment_id !== null ? $this->appointment?->client : null);
        $chosen = $this->display_name ?? $client?->display_name;
        if ($chosen !== null && $chosen !== '') {
            return $chosen;
        }
        $parts = preg_split('/\s+/', trim($this->personName())) ?: [];
        $first = (string) ($parts[0] ?? '');
        $lastInitial = count($parts) > 1 ? mb_strtoupper(mb_substr((string) end($parts), 0, 1)).'.' : '';

        return match ($format) {
            'first' => $first,
            'initials' => trim(mb_strtoupper(mb_substr($first, 0, 1)).'. '.$lastInitial),
            default => trim($first.' '.$lastInitial),
        };
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return BelongsTo<Appointment, $this> */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<Professional, $this> */
    public function preferredProfessional(): BelongsTo
    {
        return $this->belongsTo(Professional::class, 'preferred_professional_id');
    }

    /** @return BelongsTo<Professional, $this> */
    public function professional(): BelongsTo
    {
        return $this->belongsTo(Professional::class);
    }

    /** @return HasOne<Tab, $this> */
    public function tab(): HasOne
    {
        return $this->hasOne(Tab::class);
    }

    /** @return BelongsTo<Station, $this> */
    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }
}
