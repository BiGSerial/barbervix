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
 * @property int $price_cents
 * @property int|null $cost_cents
 * @property int|null $staff_price_cents preço para a equipe (1.15); null = preço normal
 * @property string $status
 */
class Product extends Model
{
    use BelongsToOrganization, HasUuids;

    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    public const EDITABLE = ['name', 'barcode', 'price_cents', 'cost_cents', 'status'];

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['status' => self::ACTIVE];

    protected function casts(): array
    {
        return ['price_cents' => 'integer', 'cost_cents' => 'integer'];
    }

    /** @return HasMany<ProductStock, $this> */
    public function stocks(): HasMany
    {
        return $this->hasMany(ProductStock::class);
    }
}
