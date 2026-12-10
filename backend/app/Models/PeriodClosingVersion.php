<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Versão imutável do encerramento (1.29): fotografia do mês e o SHA-256 do JSON canônico.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $closing_id
 * @property int $version
 * @property array<string, mixed> $snapshot
 * @property string $sha256
 * @property string|null $note
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read User|null $author
 */
class PeriodClosingVersion extends Model
{
    use BelongsToOrganization, HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'version' => 'integer', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
