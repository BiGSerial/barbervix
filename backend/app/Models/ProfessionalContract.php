<?php

namespace App\Models;

use App\Domain\Contracts\ContractKind;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Vínculo do profissional por vigência (1.24c).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $professional_id
 * @property string|null $fiscal_entity_id
 * @property string $kind
 * @property Carbon $starts_on
 * @property Carbon|null $ends_on
 * @property string|null $reference
 * @property Carbon|null $signed_on
 * @property Carbon|null $union_registered_on
 * @property int|null $salary_cents
 * @property int|null $chair_rent_cents
 * @property string|null $chair_rent_period
 * @property string|null $notes
 * @property string|null $created_by
 * @property string|null $ended_by
 * @property string|null $end_reason
 * @property-read Professional $professional
 */
class ProfessionalContract extends Model
{
    use BelongsToOrganization, HasUuids;

    public const RENT_PERIODS = ['month' => 'por mês', 'week' => 'por semana', 'day' => 'por dia'];

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date', 'ends_on' => 'date', 'signed_on' => 'date', 'union_registered_on' => 'date',
            'salary_cents' => 'integer', 'chair_rent_cents' => 'integer',
        ];
    }

    /** @return BelongsTo<Professional, $this> */
    public function professional(): BelongsTo
    {
        return $this->belongsTo(Professional::class);
    }

    public function kindEnum(): ContractKind
    {
        return ContractKind::from($this->kind);
    }

    /** Parceria com homologação informada (condição da Lei 13.352/2016 para a cota-parte). */
    public function isRegular(): bool
    {
        return $this->kind !== ContractKind::Partner->value || $this->union_registered_on !== null;
    }

    /** Vínculo vigente do profissional numa data (ou null). */
    public static function at(string $professionalId, string $date, ?string $organizationId = null): ?self
    {
        return self::query()->when($organizationId !== null, fn ($q) => $q->withoutGlobalScope('organization')->where('organization_id', $organizationId))
            ->where('professional_id', $professionalId)->where('starts_on', '<=', $date)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))->first();
    }
}
