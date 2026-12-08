<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Produto à venda (1.10). Não é excluído: é desativado (E3).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string|null $barcode
 * @property string|null $barcode_key
 * @property int|null $price_cents vazio só para insumo (1.16)
 * @property int|null $cost_cents
 * @property int|null $staff_price_cents preço para a equipe (1.15); null = preço normal
 * @property string $status
 * @property string $usage sale|supply|both (1.16)
 */
class Product extends Model
{
    use BelongsToOrganization, HasUuids;

    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    public const SALE = 'sale';

    public const SUPPLY = 'supply';

    public const BOTH = 'both';

    public const EDITABLE = ['name', 'barcode', 'price_cents', 'cost_cents', 'status'];

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['status' => self::ACTIVE, 'usage' => self::SALE];

    protected function casts(): array
    {
        return ['price_cents' => 'integer', 'cost_cents' => 'integer'];
    }

    public function forSale(): bool
    {
        return $this->usage !== self::SUPPLY;
    }

    public static function usageLabel(string $usage): string
    {
        return match ($usage) {
            self::SUPPLY => 'Insumo',
            self::BOTH => 'Venda e insumo',
            default => 'Venda',
        };
    }

    /** @return HasMany<ProductStock, $this> */
    public function stocks(): HasMany
    {
        return $this->hasMany(ProductStock::class);
    }
}
