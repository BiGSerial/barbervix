<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Conferência (1.28): N linhas do extrato ↔ M lançamentos com a mesma soma (tarifa/diferença lançada
 * à parte, com justificativa). Desfeita com motivo, nunca apagada.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $financial_account_id
 * @property int $lines_cents
 * @property int $entries_cents
 * @property string|null $adjustment_group_id
 * @property string|null $note
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property Carbon|null $undone_at
 * @property string|null $undone_by
 * @property string|null $undo_reason
 */
class ReconciliationMatch extends Model
{
    use BelongsToOrganization, HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'undone_at' => 'datetime', 'lines_cents' => 'integer', 'entries_cents' => 'integer'];
    }

    /** @return HasMany<StatementLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StatementLine::class, 'match_id');
    }

    /** @return HasMany<ReconciliationMatchEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(ReconciliationMatchEntry::class, 'match_id');
    }
}
