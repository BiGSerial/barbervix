<?php

namespace App\Actions\Products;

use App\Audit\AuditLogger;
use App\Domain\Products\Barcode;
use App\Exceptions\BusinessRuleException;
use App\Models\Product;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** Cadastro e alteração de produto (E1–E4). */
final class SaveProduct
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  array{name?: string, barcode?: string|null, price_cents?: int, cost_cents?: int|null, staff_price_cents?: int|null, status?: string}  $data */
    public function __invoke(?Product $product, array $data): Product
    {
        if (array_key_exists('barcode', $data)) {
            $data['barcode'] = Barcode::clean($data['barcode']);
            $data['barcode_key'] = $data['barcode'] === null ? null : Barcode::key($data['barcode']);
        }
        if (isset($data['name'])) {
            $data['name'] = trim((string) preg_replace('/\s+/', ' ', $data['name']));
        }

        return DB::transaction(function () use ($product, $data) {
            if (isset($data['name'])) {
                $taken = Product::query()->whereRaw('lower(name) = lower(?)', [$data['name']])
                    ->when($product, fn ($q) => $q->whereKeyNot($product->id))->exists();
                if ($taken) {
                    throw new BusinessRuleException('product_taken', 'Já existe um produto com esse nome.', 409, ['name' => ['Nome já usado.']]);
                }
            }
            if (($data['barcode_key'] ?? null) !== null) {
                $other = Product::query()->where('barcode_key', $data['barcode_key'])
                    ->when($product, fn ($q) => $q->whereKeyNot($product->id))->first();
                if ($other !== null) {
                    throw new BusinessRuleException('barcode_taken', "Este código já é do produto {$other->name}.", 409,
                        ['barcode' => ['Código já usado.']], ['product' => ['id' => $other->id, 'name' => $other->name]]);
                }
            }

            if ($product === null) {
                $product = Product::create($data);
                $this->audit->record('product.created', $product, null, self::snapshot($product));

                return $product;
            }
            /** @var Product $locked */
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $before = self::snapshot($locked);
            $locked->fill($data)->save();
            $after = self::snapshot($locked);
            $old = array_diff_assoc($before, $after);
            if ($old !== []) {
                $this->audit->record('product.updated', $locked, $old, array_intersect_key($after, $old));
            }

            return $locked;
        });
    }

    /** @return array<string, string|null> */
    private static function snapshot(Product $p): array
    {
        return [
            'name' => $p->name, 'barcode' => $p->barcode, 'price' => Money::format($p->price_cents),
            'cost' => $p->cost_cents === null ? null : Money::format($p->cost_cents),
            'staff_price' => $p->staff_price_cents === null ? null : Money::format($p->staff_price_cents), 'status' => $p->status,
        ];
    }
}
