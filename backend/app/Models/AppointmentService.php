<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Serviço do agendamento com preço e duração congelados no momento do agendamento.
 * Acessado só pelo agendamento (que já é filtrado pela organização).
 *
 * @property string $id
 * @property string $appointment_id
 * @property string $service_id
 * @property string $name
 * @property int $price_cents
 * @property int $duration_min
 * @property int $buffer_min
 * @property int $position
 */
class AppointmentService extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = ['service_id', 'name', 'price_cents', 'duration_min', 'buffer_min', 'position'];
}
