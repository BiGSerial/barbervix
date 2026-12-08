<?php

namespace App\Domain\Tabs;

use App\Models\Tab;
use App\Models\TabItem;
use App\Support\Allocation;

/** Totais da comanda, sempre calculados no servidor (regras M11–M14). */
final class TabTotals
{
    /**
     * @param  array<string, int>  $finalByItem  líquido final de cada item após o rateio do desconto geral
     * @param  array<string, int>  $discountShareByItem  parte do desconto geral de cada item
     */
    private function __construct(
        public readonly int $gross,
        public readonly int $itemDiscounts,
        public readonly int $courtesies,
        public readonly int $subtotal,
        public readonly int $discount,
        public readonly int $surcharge,
        public readonly int $total,
        public readonly array $finalByItem,
        public readonly array $discountShareByItem,
    ) {}

    public static function of(Tab $tab): self
    {
        /** @var iterable<TabItem> $items */
        $items = $tab->items;
        $gross = $itemDiscounts = $courtesies = 0;
        $nets = [];
        foreach ($items as $item) {
            $gross += $item->grossCents();
            if ($item->courtesy) {
                $courtesies += $item->grossCents();
            } else {
                $itemDiscounts += $item->discount_cents;
            }
            $nets[$item->id] = $item->netCents();
        }
        $subtotal = array_sum($nets);
        $discount = min($tab->discount_cents, $subtotal);
        $shares = Allocation::largestRemainder($discount, $nets);
        $final = [];
        foreach ($nets as $id => $net) {
            $final[$id] = $net - $shares[$id];
        }

        return new self($gross, $itemDiscounts, $courtesies, $subtotal, $discount, $tab->surcharge_cents,
            max(0, $subtotal - $discount + $tab->surcharge_cents), $final, $shares);
    }

    /** @return array<string, int> */
    public function toArray(): array
    {
        return [
            'gross_cents' => $this->gross, 'item_discounts_cents' => $this->itemDiscounts, 'courtesies_cents' => $this->courtesies,
            'subtotal_cents' => $this->subtotal, 'discount_cents' => $this->discount, 'surcharge_cents' => $this->surcharge,
            'total_cents' => $this->total,
        ];
    }
}
