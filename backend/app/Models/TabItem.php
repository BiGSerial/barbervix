<?php

namespace App\Models;

use App\Domain\Services\SupplyCost;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Serviço ou produto lançado na comanda, com nome e preço congelados. Acessado só pela comanda
 * (que já é filtrada pela organização).
 *
 * @property string $id
 * @property string $tab_id
 * @property string $kind
 * @property string|null $service_id
 * @property string|null $product_id
 * @property string $name
 * @property int $price_cents
 * @property int $quantity
 * @property string|null $professional_id
 * @property int $discount_cents
 * @property bool $courtesy
 * @property string|null $adjust_reason
 * @property int $position
 * @property int|null $material_cost_cents custo do material por unidade, congelado no lançamento (1.16, F13)
 * @property string|null $created_by
 * @property-read Professional|null $professional
 * @property-read Product|null $product
 */
class TabItem extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    public const SERVICE = 'service';

    public const PRODUCT = 'product';

    protected $attributes = ['kind' => self::SERVICE, 'quantity' => 1, 'discount_cents' => 0, 'courtesy' => false, 'position' => 0];

    protected function casts(): array
    {
        return ['price_cents' => 'integer', 'quantity' => 'integer', 'discount_cents' => 'integer', 'material_cost_cents' => 'integer', 'courtesy' => 'boolean', 'position' => 'integer'];
    }

    protected static function booted(): void
    {
        // F13: todo serviço lançado (recepção, agendamento, encaixe) leva o custo do kit daquele momento.
        static::creating(function (TabItem $item) {
            if ($item->kind === self::SERVICE && $item->service_id !== null && ! $item->isDirty('material_cost_cents')) {
                $item->material_cost_cents = SupplyCost::forService($item->service_id)?->totalCents;
            }
        });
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

    public function isProduct(): bool
    {
        return $this->kind === self::PRODUCT;
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<Professional, $this> */
    public function professional(): BelongsTo
    {
        return $this->belongsTo(Professional::class);
    }
}
