<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Money;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Regra de comissão com vigência (1.8). Não é editada: muda-se criando outra.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $unit_id
 * @property string|null $professional_id
 * @property string|null $service_id
 * @property string $type
 * @property int|null $percent_bp
 * @property int|null $amount_cents
 * @property bool $pays_courtesy
 * @property Carbon $valid_from
 * @property Carbon|null $valid_until
 * @property string|null $created_by
 * @property-read Unit|null $unit
 * @property-read Professional|null $professional
 * @property-read Service|null $service
 */
class CommissionRule extends Model
{
    use BelongsToOrganization, HasUuids;

    public const PERCENT = 'percent';

    public const FIXED = 'fixed';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['pays_courtesy' => false];

    protected function casts(): array
    {
        return [
            'percent_bp' => 'integer', 'amount_cents' => 'integer', 'pays_courtesy' => 'boolean',
            'valid_from' => 'date', 'valid_until' => 'date',
        ];
    }

    /** Peso da especificidade (C4): profissional 4, serviço 2, unidade 1. */
    public function specificity(): int
    {
        return ($this->professional_id ? 4 : 0) + ($this->service_id ? 2 : 0) + ($this->unit_id ? 1 : 0);
    }

    public function valueLabel(): string
    {
        return $this->type === self::PERCENT
            ? self::percentLabel((int) $this->percent_bp)
            : Money::format((int) $this->amount_cents).' por serviço';
    }

    public static function percentLabel(int $bp): string
    {
        return rtrim(rtrim(number_format($bp / 100, 2, ',', ''), '0'), ',').'%';
    }

    /** "40% · João S. · Corte · Centro" (cópia guardada no lançamento). */
    public function label(): string
    {
        $scope = array_filter([$this->professional?->display_name, $this->service?->name, $this->unit?->name]);

        return mb_substr($this->valueLabel().($scope ? ' · '.implode(' · ', $scope) : ' · regra geral').($this->pays_courtesy ? ' · paga cortesia' : ''), 0, 120);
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

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}
