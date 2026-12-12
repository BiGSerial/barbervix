<?php

namespace App\Models;

use App\Models\Concerns\OnCentralConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Assinatura de uma barbearia (1.38, A). Uma por barbearia.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $plan_id
 * @property int|null $price_cents
 * @property int $billing_day
 * @property Carbon $starts_on
 * @property Carbon|null $grace_until
 * @property string|null $notes
 * @property-read Plan $plan
 */
class Subscription extends Model
{
    use HasUuids, OnCentralConnection;

    protected $fillable = ['organization_id', 'plan_id', 'price_cents', 'billing_day', 'starts_on', 'grace_until', 'notes'];

    protected function casts(): array
    {
        return ['price_cents' => 'integer', 'billing_day' => 'integer', 'starts_on' => 'date', 'grace_until' => 'date'];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** Valor mensal vigente: preço próprio ou o do plano. */
    public function monthlyCents(): int
    {
        return $this->price_cents ?? $this->plan->monthly_price_cents;
    }
}
