<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Folga, férias, ausência, bloqueio ou feriado/fechamento.
 *
 * @property string $id
 * @property string $kind
 * @property string|null $unit_id
 * @property string|null $professional_id
 * @property string|null $station_id
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property bool $all_day
 * @property string|null $note
 * @property string|null $created_by
 * @property string $source
 */
class TimeBlock extends Model
{
    use BelongsToOrganization, HasUuids;

    public const KINDS = ['day_off', 'vacation', 'absence', 'block', 'holiday'];

    /** Tipos que dizem respeito à pessoa (exigem profissional). */
    public const PERSONAL_KINDS = ['day_off', 'vacation', 'absence'];

    protected $fillable = ['kind', 'unit_id', 'professional_id', 'station_id', 'starts_at', 'ends_at', 'all_day', 'note', 'created_by', 'source'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'all_day' => 'boolean'];
    }

    public static function label(string $kind): string
    {
        return match ($kind) {
            'day_off' => 'Folga',
            'vacation' => 'Férias',
            'absence' => 'Ausência',
            'block' => 'Bloqueio',
            'holiday' => 'Feriado ou fechamento',
            default => $kind,
        };
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return BelongsTo<Professional, $this> */
    public function professional(): BelongsTo
    {
        return $this->belongsTo(Professional::class);
    }

    /** @return BelongsTo<Station, $this> */
    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }
}
