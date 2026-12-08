<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Expediente semanal (trabalho ou pausa) de um profissional numa unidade.
 *
 * @property string $id
 * @property string $professional_id
 * @property string $unit_id
 * @property int $weekday
 * @property string $kind
 * @property int $start_min
 * @property int $end_min
 */
class WorkSchedule extends Model
{
    use BelongsToOrganization, HasUuids;

    public const WORK = 'work';

    public const BREAK = 'break';

    public $timestamps = false;

    protected $fillable = ['professional_id', 'unit_id', 'weekday', 'kind', 'start_min', 'end_min'];

    protected function casts(): array
    {
        return ['weekday' => 'integer', 'start_min' => 'integer', 'end_min' => 'integer'];
    }
}
