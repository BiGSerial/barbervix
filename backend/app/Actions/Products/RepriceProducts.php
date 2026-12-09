<?php

namespace App\Actions\Products;

use App\Audit\AuditLogger;
use App\Domain\Products\Pricing;
use App\Exceptions\BusinessRuleException;
use App\Models\Organization;
use App\Models\Product;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Reajuste em lote com prévia (R11–R14). O servidor sempre recalcula: nada do que a tela envia vira
 * preço, só a regra.
 */
final class RepriceProducts
{
    public const MAX = 1000;

    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /**
     * @param  array{scope: string, mode: string, percent?: int|null, markup?: string|null, rounding: string}  $rule
     * @return array{items: list<array<string, mixed>>, skipped: list<array<string, mixed>>, preview_id: string, summary: string}
     */
    public function preview(array $rule, bool $lock = false): array
    {
        $org = $this->context->organization();
        $products = Product::query()->where('status', Product::ACTIVE)->where('usage', '!=', Product::SUPPLY)
            ->when($rule['scope'] === 'markup', fn ($q) => $q->where('pricing', Product::MARKUP))
            ->when($rule['scope'] === 'fixed', fn ($q) => $q->where('pricing', Product::FIXED))
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->orderBy('name')->limit(self::MAX + 1)->get();
        if ($products->count() > self::MAX) {
            throw new BusinessRuleException('too_many_products', 'São mais de '.self::MAX.' produtos. Reajuste por partes (só "pela margem" ou só preço fixo).', 422);
        }
        $items = $skipped = [];
        foreach ($products as $p) {
            $new = $this->newPrice($p, $org, $rule);
            if (is_string($new)) {
                $skipped[] = ['id' => $p->id, 'name' => $p->name, 'reason' => $new];

                continue;
            }
            if ($new === $p->price_cents) {
                $skipped[] = ['id' => $p->id, 'name' => $p->name, 'reason' => 'Já está nesse preço.'];

                continue;
            }
            $items[] = [
                'id' => $p->id, 'name' => $p->name,
                'old_cents' => $p->price_cents, 'new_cents' => $new,
                'old_label' => Money::format((int) $p->price_cents), 'new_label' => Money::format($new),
                'change_label' => ManageStock::variation((int) $p->price_cents ?: 1, $new),
                'cost_label' => $p->cost_cents === null ? null : Money::format($p->cost_cents),
                'margin' => Pricing::margins($new, $p->cost_cents),
            ];
        }
        // Código da prévia: o que foi mostrado (produto, preço atual, preço novo, custo).
        $id = hash('sha256', json_encode(array_map(fn ($i) => [$i['id'], $i['old_cents'], $i['new_cents'], $i['cost_label']], $items)) ?: '');

        return ['items' => $items, 'skipped' => $skipped, 'preview_id' => $id,
            'summary' => count($items) === 0 ? 'Nenhum preço muda.' : (count($items) === 1 ? '1 produto muda de preço.' : count($items).' produtos mudam de preço.')];
    }

    /**
     * @param  array{scope: string, mode: string, percent?: int|null, markup?: string|null, rounding: string}  $rule
     */
    public function apply(array $rule, string $previewId): int
    {
        return DB::transaction(function () use ($rule, $previewId) {
            $preview = $this->preview($rule, lock: true);
            if (! hash_equals($preview['preview_id'], $previewId)) {
                throw new BusinessRuleException('preview_outdated', 'Algum produto mudou desde a prévia. Veja a prévia de novo antes de aplicar.', 409);
            }
            if ($preview['items'] === []) {
                throw new BusinessRuleException('nothing_to_change', 'Nenhum preço muda com essa regra.', 422);
            }
            foreach ($preview['items'] as $i) {
                Product::query()->whereKey($i['id'])->update(['price_cents' => $i['new_cents'], 'updated_at' => now()]);
            }
            $this->audit->record('product.prices_adjusted', $this->context->organization(), null, [
                'rule' => self::describe($rule), 'count' => count($preview['items']),
                'prices' => array_map(fn ($i) => "{$i['name']}: {$i['old_label']} → {$i['new_label']}", $preview['items']),
            ]);

            return count($preview['items']);
        });
    }

    /** @param  array{scope: string, mode: string, percent?: int|null, markup?: string|null, rounding: string}  $rule */
    public static function describe(array $rule): string
    {
        $how = $rule['mode'] === 'percent'
            ? (($rule['percent'] ?? 0) >= 0 ? '+' : '').($rule['percent'] ?? 0).'% sobre o preço'
            : (($rule['markup'] ?? 'own') === 'default' ? 'margem padrão sobre o custo' : 'margem de cada produto sobre o custo');

        return $how.', arredondando para '.Pricing::ROUNDING_LABELS[$rule['rounding']];
    }

    /**
     * @param  array{scope: string, mode: string, percent?: int|null, markup?: string|null, rounding: string}  $rule
     * @return int|string preço novo ou o motivo de não calcular
     */
    private function newPrice(Product $p, Organization $org, array $rule): int|string
    {
        if ($rule['mode'] === 'percent') {
            return $p->price_cents === null ? 'Sem preço de venda.'
                : (Pricing::adjust($p->price_cents, (int) ($rule['percent'] ?? 0), $rule['rounding']) ?? 'Passaria de R$ 10.000,00.');
        }
        if ($p->cost_cents === null) {
            return 'Sem custo cadastrado.';
        }
        $markup = ($rule['markup'] ?? 'own') === 'default' ? Pricing::policy($org)['default_markup_percent'] : Pricing::markupOf($p, $org);

        return Pricing::fromCost($p->cost_cents, $markup, $rule['rounding']) ?? 'Passaria de R$ 10.000,00.';
    }
}
