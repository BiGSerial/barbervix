<?php

namespace App\Actions\Products;

use App\Audit\AuditLogger;
use App\Domain\Products\Barcode;
use App\Domain\Products\Pricing;
use App\Exceptions\BusinessRuleException;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Cadastro e alteração de produto (E1–E4). */
final class SaveProduct
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /** @param  array{name?: string, barcode?: string|null, price_cents?: int|null, cost_cents?: int|null, staff_price_cents?: int|null, status?: string, usage?: string, pricing?: string, markup_percent?: int|null, package_units?: int|null, package_label?: string|null, category_id?: string|null, staff_withdrawal?: string}  $data */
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

            if (($data['category_id'] ?? null) !== null
                && ! ProductCategory::query()->whereKey($data['category_id'])->where('status', ProductCategory::ACTIVE)->exists()) {
                throw new BusinessRuleException('category_invalid', 'Escolha uma categoria ativa.', 422, ['category_id' => ['Categoria inválida.']]); // C2
            }
            if ($product === null) {
                $product = new Product($data);
                if (! array_key_exists('staff_withdrawal', $data) && $product->usage === Product::SUPPLY) {
                    $product->staff_withdrawal = Product::FREE; // R1: insumo é material da barbearia por padrão
                }
                $this->applyMarkup($product);
                self::assertUsage($product);
                $product->save();
                $this->audit->record('product.created', $product, null, self::snapshot($product));

                return $product;
            }
            /** @var Product $locked */
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $before = self::snapshot($locked);
            $locked->fill($data);
            $this->applyMarkup($locked);
            self::assertUsage($locked);
            $locked->save();
            $after = self::snapshot($locked);
            $old = array_diff_assoc($before, $after);
            if ($old !== []) {
                $this->audit->record('product.updated', $locked, $old, array_intersect_key($after, $old));
            }

            return $locked;
        });
    }

    /** R6–R7: produto "pela margem" tem o preço calculado pelo servidor; o preço enviado é ignorado. */
    private function applyMarkup(Product $p): void
    {
        if ($p->usage === Product::SUPPLY) {
            $p->pricing = Product::FIXED;

            return;
        }
        if ($p->pricing !== Product::MARKUP) {
            return;
        }
        if ($p->cost_cents === null) {
            throw new BusinessRuleException('cost_required', 'Para calcular o preço pela margem, informe o custo.', 422, ['cost_cents' => ['Informe o custo.']]);
        }
        $p->price_cents = Pricing::priceFor($p, $this->context->organization())
            ?? throw new BusinessRuleException('price_out_of_range', 'O preço calculado passa de R$ 10.000,00. Reduza a margem.', 422, ['markup_percent' => ['Margem alta demais.']]);
    }

    /** F5: insumo tem custo e não tem preço de venda; venda exige preço. */
    private static function assertUsage(Product $p): void
    {
        if ($p->usage === Product::SUPPLY) {
            $p->price_cents = null;
            if ($p->cost_cents === null) {
                throw new BusinessRuleException('cost_required', 'Insumo precisa de custo.', 422, ['cost_cents' => ['Informe o custo do insumo.']]);
            }

            return;
        }
        if ($p->price_cents === null) {
            throw new BusinessRuleException('price_required', 'Produto à venda precisa de preço.', 422, ['price_cents' => ['Informe o preço de venda.']]);
        }
    }

    /** @return array<string, string|null> */
    private static function snapshot(Product $p): array
    {
        return [
            'name' => $p->name, 'barcode' => $p->barcode, 'price' => $p->price_cents === null ? null : Money::format($p->price_cents), 'usage' => Product::usageLabel($p->usage),
            'cost' => $p->cost_cents === null ? null : Money::format($p->cost_cents),
            'staff_price' => $p->staff_price_cents === null ? null : Money::format($p->staff_price_cents), 'status' => $p->status,
            'pricing' => $p->pricing === Product::MARKUP ? 'Pela margem' : 'Preço fixo', 'markup' => $p->markup_percent === null ? null : $p->markup_percent.'%',
            'category' => $p->category_id === null ? null : ProductCategory::query()->whereKey($p->category_id)->value('name'),
            'staff_withdrawal' => Product::withdrawalLabel($p->staff_withdrawal),
            'package' => $p->package_units === null ? null : trim(($p->package_label ?? 'Embalagem').' com '.$p->package_units),
        ];
    }
}
