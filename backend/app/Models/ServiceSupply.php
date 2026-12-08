<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Item da ficha técnica do serviço (1.16): produto gasto por atendimento, em quantidade quebrada
 * (milésimos de unidade) ou pelo rendimento (atendimentos por unidade).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $service_id
 * @property string $product_id
 * @property string $mode
 * @property int|null $quantity_milli
 * @property int|null $yield_count
 * @property int $position
 * @property-read Product $product
 */
class ServiceSupply extends Model
{
    use BelongsToOrganization, HasUuids;

    public const QUANTITY = 'quantity';

    public const YIELD = 'yield';

    public const MAX_ITEMS = 30;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['quantity_milli' => 'integer', 'yield_count' => 'integer', 'position' => 'integer'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** "0,5 un por atendimento" ou "rende 40 atendimentos". */
    public function usageLabel(): string
    {
        return $this->mode === self::YIELD
            ? 'rende '.number_format((int) $this->yield_count, 0, ',', '.').' '.((int) $this->yield_count === 1 ? 'atendimento' : 'atendimentos')
            : self::quantityLabel((int) $this->quantity_milli).' por atendimento';
    }

    /** Milésimos → "0,5", "1", "0,025" (sem zeros à direita). */
    public static function quantityLabel(int $milli): string
    {
        $text = rtrim(rtrim(number_format($milli / 1000, 3, ',', '.'), '0'), ',');

        return $text === '' ? '0' : $text;
    }
}
