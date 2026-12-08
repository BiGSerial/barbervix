<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Tela do painel de chamadas (TV) de uma unidade.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $unit_id
 * @property string $name
 * @property list<string>|null $sectors
 * @property bool $show_professional
 * @property bool $sound
 * @property int $highlight_sec
 * @property int $history_count
 * @property string $layout
 * @property string|null $token_hash
 * @property string|null $pairing_code_hash
 * @property Carbon|null $pairing_expires_at
 * @property Carbon|null $paired_at
 * @property Carbon|null $last_seen_at
 * @property string $status
 * @property-read Unit $unit
 */
class Display extends Model
{
    use BelongsToOrganization, HasUuids;

    public const EDITABLE = ['unit_id', 'name', 'sectors', 'show_professional', 'sound', 'highlight_sec', 'history_count', 'layout', 'status'];

    protected $fillable = self::EDITABLE;

    protected $hidden = ['token_hash', 'pairing_code_hash'];

    protected $attributes = ['show_professional' => true, 'sound' => true, 'highlight_sec' => 20, 'history_count' => 6, 'layout' => 'professionals', 'status' => 'active'];

    protected function casts(): array
    {
        return [
            'sectors' => 'array', 'show_professional' => 'boolean', 'sound' => 'boolean',
            'highlight_sec' => 'integer', 'history_count' => 'integer',
            'pairing_expires_at' => 'datetime', 'paired_at' => 'datetime', 'last_seen_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
