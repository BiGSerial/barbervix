<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Horário de funcionamento: intervalo [start_min, end_min) no dia da semana (0 = domingo), fuso da unidade.
 *
 * @property string $id
 * @property string $unit_id
 * @property int $weekday
 * @property int $start_min
 * @property int $end_min
 */
class UnitHour extends Model
{
    use BelongsToOrganization, HasUuids;

    public $timestamps = false;

    protected $fillable = ['unit_id', 'weekday', 'start_min', 'end_min'];

    protected function casts(): array
    {
        return ['weekday' => 'integer', 'start_min' => 'integer', 'end_min' => 'integer'];
    }
}
