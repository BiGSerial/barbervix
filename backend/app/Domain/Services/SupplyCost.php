<?php

namespace App\Domain\Services;

use App\Models\Product;
use App\Models\ServiceSupply;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * Custo do material por atendimento (1.16, F1–F4). Conta em milésimos de centavo (inteiros), arredonda
 * o total uma vez para centavos (meio centavo para cima) e distribui o total entre os itens pelo maior
 * resto, para que a soma exibida feche com o total.
 */
final class SupplyCost
{
    /** Milésimos de centavo por centavo. */
    private const SCALE = 1000;

    /**
     * @param  list<array{supply: ServiceSupply, cost_cents: int|null}>  $items  custo do item já distribuído (null = produto sem custo)
     * @param  list<string>  $missing  produtos do kit sem custo cadastrado
     * @param  list<string>  $inactive  produtos do kit desativados
     */
    private function __construct(
        public readonly int $totalCents,
        public readonly array $items,
        public readonly array $missing,
        public readonly array $inactive,
    ) {}

    /** Custo do kit de um serviço; null se o serviço não tem ficha técnica. */
    public static function forService(string $serviceId): ?self
    {
        $supplies = ServiceSupply::query()->with('product')->where('service_id', $serviceId)->orderBy('position')->get();

        return $supplies->isEmpty() ? null : self::of($supplies);
    }

    /** @param  Collection<int, ServiceSupply>  $supplies  com o produto carregado */
    public static function of(Collection $supplies): self
    {
        $exact = [];
        $missing = $inactive = [];
        foreach ($supplies->values() as $i => $supply) {
            $product = $supply->product;
            if ($product->status !== Product::ACTIVE) {
                $inactive[] = $product->name;
            }
            if ($product->cost_cents === null) {
                $missing[] = $product->name;
                $exact[$i] = null;

                continue;
            }
            $exact[$i] = self::exactMilliCents($product->cost_cents, $supply);
        }

        $known = array_filter($exact, fn (?int $v) => $v !== null);
        $sum = array_sum($known);
        $total = intdiv($sum + intdiv(self::SCALE, 2), self::SCALE); // F4: uma vez, meio centavo para cima

        // Maior resto (ADR-0005): parte inteira de cada item e o que falta para o total vai aos maiores restos.
        $parts = $remainders = [];
        foreach ($known as $i => $value) {
            $parts[$i] = intdiv($value, self::SCALE);
            $remainders[$i] = $value % self::SCALE;
        }
        $left = $total - array_sum($parts);
        $order = array_keys($remainders);
        usort($order, fn ($a, $b) => $remainders[$b] <=> $remainders[$a] ?: $a <=> $b);
        foreach (array_slice($order, 0, max(0, $left)) as $i) {
            $parts[$i]++;
        }

        $items = [];
        foreach ($supplies->values() as $i => $supply) {
            $items[] = ['supply' => $supply, 'cost_cents' => $parts[$i] ?? null];
        }

        return new self($total, $items, $missing, $inactive);
    }

    /** Custo exato de um item em milésimos de centavo (F3). */
    public static function exactMilliCents(int $costCents, ServiceSupply $supply): int
    {
        if ($supply->mode === ServiceSupply::YIELD) {
            $yield = max(1, (int) $supply->yield_count);

            return intdiv($costCents * self::SCALE * 2 + $yield, $yield * 2); // custo ÷ rendimento, arredondado
        }

        // quantidade em milésimos de unidade × custo em centavos = milésimos de centavo (exato)
        return $costCents * (int) $supply->quantity_milli;
    }

    public function complete(): bool
    {
        return $this->missing === [];
    }

    /** @return array<string, mixed> */
    public function toArray(bool $withCost): array
    {
        return [
            'items' => array_map(fn (array $row) => [
                'product_id' => $row['supply']->product_id,
                'product_name' => $row['supply']->product->name,
                'product_active' => $row['supply']->product->status === Product::ACTIVE,
                'mode' => $row['supply']->mode,
                'quantity' => $row['supply']->quantity_milli === null ? null : ServiceSupply::quantityLabel($row['supply']->quantity_milli),
                'yield_count' => $row['supply']->yield_count,
                'usage_label' => $row['supply']->usageLabel(),
            ] + ($withCost ? [
                'cost_cents' => $row['cost_cents'],
                'cost_label' => $row['cost_cents'] === null ? 'Sem custo' : Money::format($row['cost_cents']),
                'product_cost_label' => $row['supply']->product->cost_cents === null ? null : Money::format($row['supply']->product->cost_cents),
            ] : []), $this->items),
            'warnings' => array_values(array_filter([
                $this->missing === [] ? null : 'Sem custo cadastrado (conta como zero): '.implode(', ', $this->missing).'.',
                $this->inactive === [] ? null : 'Produto desativado no kit: '.implode(', ', $this->inactive).'.',
            ])),
        ] + ($withCost ? [
            'total_cents' => $this->totalCents,
            'total_label' => Money::format($this->totalCents),
            'complete' => $this->complete(),
        ] : []);
    }
}
