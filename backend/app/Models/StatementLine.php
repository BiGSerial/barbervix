<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Linha do extrato (1.28). Evidência externa: nunca altera o registro financeiro por si só.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $import_id
 * @property string $financial_account_id
 * @property Carbon $posted_on
 * @property int $amount_cents
 * @property string $description
 * @property string|null $reference
 * @property string $dedupe_key
 * @property bool $duplicate
 * @property string $status
 * @property string|null $ignore_reason
 * @property string|null $match_id
 * @property-read StatementImport $import
 */
class StatementLine extends Model
{
    use BelongsToOrganization, HasUuids;

    public const STAGED = 'staged';

    public const PENDING = 'pending';

    public const MATCHED = 'matched';

    public const IGNORED = 'ignored';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['posted_on' => 'date', 'amount_cents' => 'integer', 'duplicate' => 'boolean'];
    }

    /** @return BelongsTo<StatementImport, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(StatementImport::class, 'import_id');
    }
}
