<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Histórico do encerramento (1.29): conferência, encerramento, disponibilização, validação,
 * devolução e reabertura, com quem, quando e o motivo/observação.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $closing_id
 * @property string $action
 * @property string $from_status
 * @property string $to_status
 * @property int $version
 * @property string|null $note
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read User|null $author
 */
class PeriodClosingEvent extends Model
{
    use BelongsToOrganization, HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
