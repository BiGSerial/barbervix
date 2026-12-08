<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cadeira em que o profissional está no dia (1.13).
 *
 * @property string $id
 * @property string $unit_id
 * @property string $professional_id
 * @property string $day Y-m-d (data local da unidade)
 * @property string $station_id
 * @property string|null $set_by
 * @property-read Station $station
 */
class ProfessionalDayStation extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $fillable = ['unit_id', 'professional_id', 'day', 'station_id', 'set_by'];

    /** @return BelongsTo<Station, $this> */
    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }
}
