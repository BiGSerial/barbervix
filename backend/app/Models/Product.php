<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
 * @property string $pricing fixed|markup (1.20)
 * @property int|null $markup_percent vazio = margem padrão da barbearia
 * @property int|null $package_units unidades por embalagem (sugestão da entrada)
 * @property string|null $package_label
 * @property string|null $category_id (1.20b)
 * @property string $staff_withdrawal charged|free: retirada pelo profissional cobrada ou material da barbearia
 * @property-read ProductCategory|null $category
 */
class Product extends Model
{
    use BelongsToOrganization, HasUuids;

    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    public const SALE = 'sale';

    public const SUPPLY = 'supply';

    public const BOTH = 'both';

    public const FIXED = 'fixed';

    public const MARKUP = 'markup';

    public const CHARGED = 'charged';

    public const FREE = 'free';

    public const EDITABLE = ['name', 'barcode', 'price_cents', 'cost_cents', 'status'];

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['status' => self::ACTIVE, 'usage' => self::SALE, 'pricing' => self::FIXED, 'staff_withdrawal' => self::CHARGED];

    protected function casts(): array
    {
        return ['price_cents' => 'integer', 'cost_cents' => 'integer', 'staff_price_cents' => 'integer', 'markup_percent' => 'integer', 'package_units' => 'integer'];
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

    /** @return BelongsTo<ProductCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class);
    }

    public static function withdrawalLabel(string $mode): string
    {
        return $mode === self::FREE ? 'Material da barbearia' : 'Cobrar do profissional';
    }

    /** @return HasMany<ProductStock, $this> */
    public function stocks(): HasMany
    {
        return $this->hasMany(ProductStock::class);
    }
}
