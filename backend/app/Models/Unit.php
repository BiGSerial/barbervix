<?php

namespace App\Models;

use App\Domain\Cash\PaymentMethodDefaults;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string $timezone
 * @property string|null $phone
 * @property string|null $address_line
 * @property string|null $city
 * @property string|null $state
 * @property string|null $latitude
 * @property string|null $longitude
 * @property int $checkin_radius_m
 * @property int $slot_interval_min
 * @property int $late_tolerance_min
 * @property string $panel_name_format
 * @property int $checkin_deadline_min
 * @property string $appointment_priority
 * @property string $status
 * @property string|null $fiscal_entity_id empresa (CNPJ) da unidade (1.24a)
 * @property int $wait_target_minutes meta de espera do cliente (1.26)
 */
class Unit extends Model
{
    use BelongsToOrganization, HasUuids;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    /** Campos aceitos pelas Actions; organization_id nunca vem do cliente. */
    public const EDITABLE = [
        'name', 'timezone', 'phone', 'address_line', 'city', 'state', 'slot_interval_min', 'late_tolerance_min', 'panel_name_format',
        'checkin_deadline_min', 'appointment_priority',
        'latitude', 'longitude', 'checkin_radius_m', 'status',
    ];

    protected $fillable = self::EDITABLE;

    protected $attributes = [
        'timezone' => 'America/Sao_Paulo',
        'checkin_radius_m' => 150,
        'slot_interval_min' => 15,
        'late_tolerance_min' => 15,
        'checkin_deadline_min' => -15,
        'appointment_priority' => 'from_check_in',
        'panel_name_format' => 'first_initial',
        'status' => self::STATUS_ACTIVE,
    ];

    protected function casts(): array
    {
        return [
            'checkin_radius_m' => 'integer',
            'checkin_deadline_min' => 'integer',
        ];
    }

    /** @return HasMany<Station, $this> */
    public function stations(): HasMany
    {
        return $this->hasMany(Station::class);
    }

    /** @return HasMany<UnitHour, $this> */
    public function hours(): HasMany
    {
        return $this->hasMany(UnitHour::class);
    }

    protected static function booted(): void
    {
        // Toda unidade nasce com as formas de pagamento padrão (1.7), por qualquer caminho de criação.
        static::created(fn (self $unit) => PaymentMethodDefaults::insertFor($unit->organization_id, $unit->id));
    }
}
