<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Encerramento mensal de uma empresa (CNPJ) (1.29).
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $fiscal_entity_id
 * @property Carbon $competence
 * @property string $status
 * @property int $version
 * @property string|null $current_version_id
 * @property-read FiscalEntity|null $fiscalEntity
 */
class PeriodClosing extends Model
{
    use BelongsToOrganization, HasUuids;

    public const OPEN = 'open';

    public const REVIEW = 'review';

    public const CLOSED = 'closed';

    public const DELIVERED = 'delivered';

    public const VALIDATED = 'validated';

    /** Estados em que o mês está travado para lançamentos. */
    public const LOCKED = [self::CLOSED, self::DELIVERED, self::VALIDATED];

    public const LABELS = [
        self::OPEN => 'Aberto', self::REVIEW => 'Em conferência', self::CLOSED => 'Encerrado',
        self::DELIVERED => 'Disponibilizado ao contador', self::VALIDATED => 'Validado pelo contador',
    ];

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['competence' => 'date', 'version' => 'integer'];
    }

    /** @return BelongsTo<FiscalEntity, $this> */
    public function fiscalEntity(): BelongsTo
    {
        return $this->belongsTo(FiscalEntity::class);
    }

    /** @return HasMany<PeriodClosingVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(PeriodClosingVersion::class, 'closing_id');
    }

    /** @return HasMany<PeriodClosingEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(PeriodClosingEvent::class, 'closing_id');
    }

    public function locked(): bool
    {
        return in_array($this->status, self::LOCKED, true);
    }
}
