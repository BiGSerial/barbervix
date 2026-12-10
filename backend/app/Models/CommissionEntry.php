<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Lançamento de comissão de um item de comanda paga, com a cópia da regra aplicada (1.8).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $unit_id
 * @property string $tab_id
 * @property string $tab_item_id
 * @property string $professional_id
 * @property string $cash_session_id
 * @property Carbon $business_date
 * @property string $item_name
 * @property string|null $rule_id
 * @property string $rule_label
 * @property string|null $rule_type
 * @property int|null $percent_bp
 * @property int|null $rule_amount_cents
 * @property int $base_cents
 * @property int $amount_cents
 * @property string $status
 * @property string|null $reversal_of
 * @property Carbon|null $released_at
 * @property Carbon $created_at
 * @property string|null $payout_id
 * @property string|null $contract_kind vínculo no dia do atendimento (1.24c)
 * @property bool|null $contract_regular
 * @property-read Tab $tab
 * @property-read Professional $professional
 */
class CommissionEntry extends Model
{
    use BelongsToOrganization, HasUuids;

    public const UPDATED_AT = null;

    public const EXPECTED = 'expected';

    public const RELEASED = 'released';

    public const CANCELLED = 'cancelled';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'business_date' => 'date', 'percent_bp' => 'integer', 'rule_amount_cents' => 'integer',
            'base_cents' => 'integer', 'amount_cents' => 'integer', 'released_at' => 'datetime', 'created_at' => 'datetime', 'contract_regular' => 'boolean',
        ];
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::EXPECTED => 'Previsto',
            self::RELEASED => 'Liberado',
            self::CANCELLED => 'Cancelado',
            default => $status,
        };
    }

    /** @return BelongsTo<Tab, $this> */
    public function tab(): BelongsTo
    {
        return $this->belongsTo(Tab::class);
    }

    /** @return BelongsTo<Professional, $this> */
    public function professional(): BelongsTo
    {
        return $this->belongsTo(Professional::class);
    }
}
