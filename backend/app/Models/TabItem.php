<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Serviço lançado na comanda, com nome e preço congelados. Acessado só pela comanda
 * (que já é filtrada pela organização).
 *
 * @property string $id
 * @property string $tab_id
 * @property string $service_id
 * @property string $name
 * @property int $price_cents
 * @property int $quantity
 * @property string $professional_id
 * @property int $discount_cents
 * @property bool $courtesy
 * @property string|null $adjust_reason
 * @property int $position
 * @property string|null $created_by
 * @property-read Professional $professional
 */
class TabItem extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $attributes = ['quantity' => 1, 'discount_cents' => 0, 'courtesy' => false, 'position' => 0];

    protected function casts(): array
    {
        return ['price_cents' => 'integer', 'quantity' => 'integer', 'discount_cents' => 'integer', 'courtesy' => 'boolean', 'position' => 'integer'];
    }

    public function grossCents(): int
    {
        return $this->price_cents * $this->quantity;
    }

    /** Líquido antes do rateio do desconto geral (M11). */
    public function netCents(): int
    {
        return $this->courtesy ? 0 : $this->grossCents() - $this->discount_cents;
    }

    /** @return BelongsTo<Professional, $this> */
    public function professional(): BelongsTo
    {
        return $this->belongsTo(Professional::class);
    }
}
