<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Importação de extrato (1.28): prévia → confirmada ou cancelada.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $financial_account_id
 * @property string|null $document_id
 * @property string $format
 * @property string $status
 * @property Carbon $period_from
 * @property Carbon $period_to
 * @property string|null $account_ref
 * @property bool $account_mismatch
 * @property int $lines_count
 * @property int $duplicates_count
 * @property int $credits_cents
 * @property int $debits_cents
 * @property string|null $created_by
 * @property string|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property Carbon $created_at
 * @property-read FinancialAccount $financialAccount
 */
class StatementImport extends Model
{
    use BelongsToOrganization, HasUuids;

    public const PREVIEW = 'preview';

    public const CONFIRMED = 'confirmed';

    public const CANCELLED = 'cancelled';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['period_from' => 'date', 'period_to' => 'date', 'account_mismatch' => 'boolean', 'confirmed_at' => 'datetime',
            'lines_count' => 'integer', 'duplicates_count' => 'integer', 'credits_cents' => 'integer', 'debits_cents' => 'integer'];
    }

    /** @return BelongsTo<FinancialAccount, $this> */
    public function financialAccount(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class);
    }

    /** @return HasMany<StatementLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StatementLine::class, 'import_id');
    }
}
