<?php

namespace App\Actions\Tabs;

use App\Audit\AuditLogger;
use App\Domain\Agenda\Availability;
use App\Domain\Agenda\ServiceSelection;
use App\Domain\Products\StockLedger;
use App\Domain\Tabs\TabAccess;
use App\Domain\Tabs\TabTotals;
use App\Exceptions\BusinessRuleException;
use App\Models\CheckoutAttempt;
use App\Models\NfseDocument;
use App\Models\Product;
use App\Models\Professional;
use App\Models\StockMovement;
use App\Models\Tab;
use App\Models\TabItem;
use App\Models\Unit;
use App\Models\Visit;
use App\Support\Money;
use App\Support\Realtime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Comanda do atendimento: abertura, itens, ajustes, fechamento e cancelamento (regras M1–M20). */
final class ManageTab
{
    public function __construct(private readonly AuditLogger $audit, private readonly TabAccess $access) {}

    /**
     * Abre a comanda da passagem (M1–M3). Deve ser chamado dentro de uma transação.
     * Se já existir, devolve a existente.
     */
    public function openFor(Visit $visit): Tab
    {
        $existing = Tab::query()->where('visit_id', $visit->id)->first();
        if ($existing !== null) {
            return $existing;
        }
        /** @var Unit $unit */
        $unit = Unit::query()->whereKey($visit->unit_id)->lockForUpdate()->firstOrFail(); // serializa o número do dia
        $date = CarbonImmutable::now()->setTimezone($unit->timezone)->toDateString();
        $number = (int) Tab::query()->where('unit_id', $unit->id)->where('business_date', $date)->max('number') + 1;
        $appointment = $visit->appointment;

        $tab = Tab::create([
            'unit_id' => $unit->id, 'visit_id' => $visit->id, 'appointment_id' => $visit->appointment_id,
            'client_id' => $visit->client_id ?? $appointment?->client_id, 'walk_in_name' => $visit->walk_in_name,
            'professional_id' => $visit->professional_id, 'business_date' => $date, 'number' => $number,
            'status' => Tab::OPEN, 'created_by' => auth()->id(),
        ]);

        $professionalId = $visit->professional_id ?? $appointment?->professional_id;
        if ($professionalId !== null) {
            $position = 0;
            if ($appointment !== null) {
                foreach ($appointment->items as $item) {
                    $tab->items()->create([
                        'service_id' => $item->service_id, 'name' => $item->name, 'price_cents' => $item->price_cents,
                        'professional_id' => $professionalId, 'position' => $position++, 'created_by' => auth()->id(),
                    ]);
                }
            } elseif ($visit->service_ids) {
                try {
                    $informed = ServiceSelection::resolve($unit, $visit->service_ids)->items;
                } catch (BusinessRuleException) {
                    $informed = []; // serviço informado no encaixe saiu do catálogo: a recepção lança na comanda
                }
                foreach ($informed as $item) {
                    $tab->items()->create([
                        'service_id' => $item['service_id'], 'name' => $item['name'], 'price_cents' => $item['price_cents'],
                        'professional_id' => $professionalId, 'position' => $position++, 'created_by' => auth()->id(),
                    ]);
                }
            }
        }
        $tab->load('items');
        $this->audit->record('tab.opened', $tab, null, ['number' => $number, 'total' => Money::format(TabTotals::of($tab)->total)], $unit->id);

        return $tab;
    }

    /** Abertura manual pela recepção (M3). */
    public function open(Visit $visit): Tab
    {
        if (! $this->access->canManage($visit->unit)) {
            throw new BusinessRuleException('forbidden', 'Você não tem permissão para esta ação.', 403);
        }
        if (in_array($visit->status, [Visit::MISSED, Visit::LEFT], true)) {
            throw new BusinessRuleException('visit_not_active', 'Esta passagem foi encerrada sem atendimento.', 409);
        }

        return DB::transaction(fn () => $this->openFor($visit));
    }

    /**
     * Lança serviço (M4–M6) ou produto (E9–E11, com baixa do estoque) na comanda.
     *
     * @param  array{id?: string|null, service_id?: string|null, product_id?: string|null, professional_id?: string|null, quantity?: int}  $data
     */
    public function addItem(Tab $tab, int $version, array $data): TabItem
    {
        if (isset($data['id'])) {
            $existing = TabItem::query()->whereKey($data['id'])->first();
            if ($existing !== null) {
                if ($existing->tab_id !== $tab->id) {
                    throw new BusinessRuleException('duplicate_id', 'Este identificador já foi usado.', 409);
                }

                return $existing; // repetição do mesmo pedido (M20)
            }
        }

        return $this->mutate($tab, $version, function (Tab $tab) use ($data) {
            if (! $this->access->canEditItems($tab)) {
                throw $this->notEditable($tab);
            }
            if ($tab->items->count() >= Tab::MAX_ITEMS) {
                throw new BusinessRuleException('too_many_items', 'No máximo '.Tab::MAX_ITEMS.' itens por comanda.');
            }
            if (isset($data['product_id'])) {
                return $this->addProduct($tab, $data);
            }
            $service = ServiceSelection::resolve($tab->unit, [(string) ($data['service_id'] ?? '')])->items[0];
            $professional = $this->professionalFor($tab, $data['professional_id'] ?? null);
            $item = new TabItem([
                'service_id' => $service['service_id'], 'name' => $service['name'], 'price_cents' => $service['price_cents'],
                'quantity' => $data['quantity'] ?? 1, 'professional_id' => $professional->id,
                'position' => ((int) $tab->items->max('position')) + 1, 'created_by' => auth()->id(),
            ]);
            if (isset($data['id'])) {
                $item->id = $data['id']; // id do cliente para repetição segura (M20)
            }
            $tab->items()->save($item);
            $this->audit->record('tab.item_added', $tab, null, [
                'item' => $item->name, 'quantity' => $item->quantity, 'price' => Money::format($item->price_cents), 'professional' => $professional->display_name,
            ], $tab->unit_id);

            return $item;
        });
    }

    /** @param  array{id?: string|null, product_id?: string|null, professional_id?: string|null, quantity?: int}  $data */
    private function addProduct(Tab $tab, array $data): TabItem
    {
        $product = Product::query()->whereKey($data['product_id'] ?? null)->where('status', Product::ACTIVE)->first();
        if ($product === null) {
            throw new BusinessRuleException('product_unavailable', 'Produto inativo ou não encontrado.', 422, ['product_id' => ['Produto indisponível.']]);
        }
        if (! $product->forSale()) {
            throw new BusinessRuleException('product_not_for_sale', 'Insumo não é vendido na comanda.', 422, ['product_id' => ['Produto de uso interno.']]); // F6
        }
        $professional = isset($data['professional_id']) ? $this->professionalFor($tab, $data['professional_id']) : null;
        $professionalId = $professional !== null ? $professional->id : $tab->professional_id; // E11
        $item = new TabItem([
            'kind' => TabItem::PRODUCT, 'product_id' => $product->id, 'name' => $product->name, 'price_cents' => (int) $product->price_cents,
            'quantity' => $data['quantity'] ?? 1, 'professional_id' => $professionalId,
            'position' => ((int) $tab->items->max('position')) + 1, 'created_by' => auth()->id(),
        ]);
        if (isset($data['id'])) {
            $item->id = $data['id'];
        }
        $tab->items()->save($item);
        $move = StockLedger::move($product, $tab->unit_id, StockMovement::SALE, -$item->quantity, ['tab_id' => $tab->id, 'tab_item_id' => $item->id]); // E10
        $this->audit->record('tab.item_added', $tab, null, array_filter([
            'item' => $item->name, 'quantity' => $item->quantity, 'price' => Money::format($item->price_cents),
            'professional' => $professional?->display_name, 'balance' => $move->balance_after,
        ], fn ($v) => $v !== null), $tab->unit_id);

        return $item;
    }

    /**
     * Devolve ao estoque os produtos dos itens (E12).
     *
     * @param  iterable<TabItem>  $items
     */
    private function returnProducts(Tab $tab, iterable $items): void
    {
        foreach ($items as $item) {
            if ($item->isProduct() && $item->product_id !== null) {
                /** @var Product $product */
                $product = Product::query()->whereKey($item->product_id)->firstOrFail();
                StockLedger::move($product, $tab->unit_id, StockMovement::SALE_RETURN, $item->quantity, ['tab_id' => $tab->id, 'tab_item_id' => $item->id]);
            }
        }
    }

    public function removeItem(Tab $tab, TabItem $item, int $version): Tab
    {
        return $this->mutate($tab, $version, function (Tab $tab) use ($item) {
            if (! $this->access->canEditItems($tab)) {
                throw $this->notEditable($tab);
            }
            $this->returnProducts($tab, [$item]);
            $item->delete();
            $this->audit->record('tab.item_removed', $tab, ['item' => $item->name, 'total' => Money::format($item->netCents())], null, $tab->unit_id);

            return $tab;
        });
    }

    public function changeProfessional(Tab $tab, TabItem $item, int $version, string $professionalId): Tab
    {
        return $this->mutate($tab, $version, function (Tab $tab) use ($item, $professionalId) {
            if (! $this->access->canManage($tab->unit) || $tab->status !== Tab::OPEN) {
                throw $this->notEditable($tab);
            }
            $before = $item->professional?->display_name;
            $professional = $this->professionalFor($tab, $professionalId);
            $item->forceFill(['professional_id' => $professional->id])->save();
            $this->audit->record('tab.item_updated', $tab, ['item' => $item->name, 'professional' => $before], ['professional' => $professional->display_name], $tab->unit_id);

            return $tab;
        });
    }

    /**
     * Desconto ou cortesia no item (M7, M8, M10).
     *
     * @param  array{type: 'amount'|'percent', value: int|float}|null  $discount
     */
    public function adjustItem(Tab $tab, TabItem $item, int $version, ?array $discount, bool $courtesy, string $reason): Tab
    {
        return $this->mutate($tab, $version, function (Tab $tab) use ($item, $discount, $courtesy, $reason) {
            $this->assertCanDiscount($tab);
            $cents = $courtesy ? 0 : $this->toCents($discount, $item->grossCents(), 'discount');
            if ($cents > $item->grossCents()) {
                throw new BusinessRuleException('discount_too_high', 'O desconto não pode passar do valor do item ('.Money::format($item->grossCents()).').', 422, ['discount' => ['Desconto maior que o valor do item.']]);
            }
            $old = ['item' => $item->name, 'discount' => Money::format($item->discount_cents), 'courtesy' => $item->courtesy];
            $item->forceFill(['discount_cents' => $cents, 'courtesy' => $courtesy, 'adjust_reason' => ($cents > 0 || $courtesy) ? $reason : null])->save();
            $this->audit->record($courtesy ? 'tab.item_courtesy' : 'tab.item_discounted', $tab, $old, [
                'discount' => Money::format($cents), 'courtesy' => $courtesy, 'reason' => $reason,
            ], $tab->unit_id);

            return $tab;
        });
    }

    /**
     * Desconto geral e acréscimo (M9, M10).
     *
     * @param  array{type: 'amount'|'percent', value: int|float}|null  $discount
     */
    public function adjust(Tab $tab, int $version, ?array $discount, int $surchargeCents, string $reason): Tab
    {
        return $this->mutate($tab, $version, function (Tab $tab) use ($discount, $surchargeCents, $reason) {
            $this->assertCanDiscount($tab);
            $base = TabTotals::of($tab)->subtotal;
            $cents = $this->toCents($discount, $base, 'discount');
            if ($cents > $base) {
                throw new BusinessRuleException('discount_too_high', 'O desconto não pode passar do subtotal ('.Money::format($base).').', 422, ['discount' => ['Desconto maior que o subtotal.']]);
            }
            $old = ['discount' => Money::format($tab->discount_cents), 'surcharge' => Money::format($tab->surcharge_cents)];
            $tab->forceFill([
                'discount_cents' => $cents, 'discount_reason' => $cents > 0 ? $reason : null,
                'surcharge_cents' => $surchargeCents, 'surcharge_reason' => $surchargeCents > 0 ? $reason : null,
            ]);
            $this->audit->record('tab.adjusted', $tab, $old, ['discount' => Money::format($cents), 'surcharge' => Money::format($surchargeCents), 'reason' => $reason], $tab->unit_id);

            return $tab;
        });
    }

    /** Fechar para cobrança (M15). */
    public function close(Tab $tab, int $version, bool $automatic = false): Tab
    {
        $run = function (Tab $tab) use ($automatic) {
            if (! $automatic && ! $this->access->canManage($tab->unit)) {
                throw new BusinessRuleException('forbidden', 'Você não tem permissão para esta ação.', 403);
            }
            if ($tab->status !== Tab::OPEN) {
                throw new BusinessRuleException('invalid_transition', 'A comanda não está aberta.', 409);
            }
            if ($tab->items->isEmpty()) {
                throw new BusinessRuleException('tab_empty', 'Inclua ao menos um serviço antes de fechar a comanda.', 409);
            }
            $tab->forceFill(['status' => Tab::CLOSED, 'closed_at' => now(), 'closed_by' => auth()->id()]);
            $this->audit->record('tab.closed', $tab, null, ['total' => Money::format(TabTotals::of($tab)->total)] + ($automatic ? ['automatic' => true] : []), $tab->unit_id);

            return $tab;
        };

        return $automatic ? $this->mutateLocked($tab, $run) : $this->mutate($tab, $version, $run);
    }

    /** Fecha automaticamente ao finalizar o atendimento, se houver itens (M15). Dentro da transação da fila. */
    public function closeOnFinish(Visit $visit): void
    {
        $tab = Tab::query()->where('visit_id', $visit->id)->first();
        if ($tab !== null && $tab->status === Tab::OPEN && $tab->items()->exists()) {
            $this->close($tab, $tab->version, automatic: true);
        }
    }

    /** DPS/NFS-e viva congela os serviços da comanda: descartar o rascunho ou cancelar a nota antes. */
    private static function assertNoNfse(Tab $tab): void
    {
        if (NfseDocument::liveForTab($tab->id) !== null) {
            throw new BusinessRuleException('tab_has_nfse', 'Esta comanda tem DPS/NFS-e em andamento ou autorizada. Descarte o rascunho ou cancele a nota antes.', 409);
        }
    }

    /** Cobrança externa pendente congela a comanda (1.33a). */
    private static function assertNoCheckout(Tab $tab): void
    {
        if (CheckoutAttempt::pendingFor($tab->id) !== null) {
            throw new BusinessRuleException('checkout_in_progress', 'Há uma cobrança externa aguardando nesta comanda. Cancele-a antes.', 409);
        }
    }

    public function reopen(Tab $tab, int $version): Tab
    {
        return $this->mutate($tab, $version, function (Tab $tab) {
            if (! $this->access->canManage($tab->unit) || $tab->status !== Tab::CLOSED) {
                throw new BusinessRuleException('invalid_transition', 'Só uma comanda aguardando pagamento pode ser reaberta.', 409);
            }
            self::assertNoCheckout($tab);
            self::assertNoNfse($tab);
            $tab->forceFill(['status' => Tab::OPEN, 'closed_at' => null, 'closed_by' => null]);
            $this->audit->record('tab.reopened', $tab, ['status' => Tab::statusLabel(Tab::CLOSED)], ['status' => Tab::statusLabel(Tab::OPEN)], $tab->unit_id);

            return $tab;
        });
    }

    public function cancel(Tab $tab, int $version, string $reason): Tab
    {
        return $this->mutate($tab, $version, function (Tab $tab) use ($reason) {
            if (! in_array('cancel', $this->access->actions($tab), true)) {
                throw new BusinessRuleException('invalid_transition', 'Esta comanda não pode ser cancelada.', 409);
            }
            self::assertNoCheckout($tab);
            self::assertNoNfse($tab);
            $before = Tab::statusLabel($tab->status);
            $this->returnProducts($tab, $tab->items);
            $tab->forceFill(['status' => Tab::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => auth()->id(), 'cancel_reason' => $reason]);
            $this->audit->record('tab.cancelled', $tab, ['status' => $before], ['status' => Tab::statusLabel(Tab::CANCELLED), 'reason' => $reason], $tab->unit_id);

            return $tab;
        });
    }

    /**
     * Trava a comanda, confere a versão (M19), aplica a mudança e incrementa a versão.
     *
     * @template T
     *
     * @param  callable(Tab): T  $change
     * @return T
     */
    private function mutate(Tab $tab, int $version, callable $change): mixed
    {
        return DB::transaction(function () use ($tab, $version, $change) {
            $locked = $this->lock($tab);
            if ($locked->version !== $version) {
                throw new BusinessRuleException('tab_changed', 'Outra pessoa alterou esta comanda. Confira os dados atualizados.', 409, [], ['version' => $locked->version]);
            }

            return $this->apply($locked, $change);
        });
    }

    /**
     * @template T
     *
     * @param  callable(Tab): T  $change
     * @return T
     */
    private function mutateLocked(Tab $tab, callable $change): mixed
    {
        return $this->apply($this->lock($tab), $change);
    }

    private function lock(Tab $tab): Tab
    {
        /** @var Tab $locked */
        $locked = Tab::query()->whereKey($tab->id)->lockForUpdate()->firstOrFail();
        $locked->setRelation('unit', $tab->unit);
        $locked->load('items.professional');

        return $locked;
    }

    /**
     * @template T
     *
     * @param  callable(Tab): T  $change
     * @return T
     */
    private function apply(Tab $locked, callable $change): mixed
    {
        $result = $change($locked);
        $locked->forceFill(['version' => $locked->version + 1])->save();
        Realtime::changed($locked->unit_id, 'queue');

        return $result;
    }

    private function assertCanDiscount(Tab $tab): void
    {
        if ($tab->status !== Tab::OPEN) {
            throw $this->notEditable($tab);
        }
        if (! $this->access->canDiscount($tab)) {
            throw new BusinessRuleException('forbidden', 'Desconto, cortesia e acréscimo exigem permissão da gerência.', 403);
        }
    }

    /** @param  array{type: 'amount'|'percent', value: int|float}|null  $discount */
    private function toCents(?array $discount, int $base, string $field): int
    {
        if ($discount === null) {
            return 0;
        }
        if ($discount['type'] === 'percent') {
            $percent = (float) $discount['value'];
            if ($percent <= 0 || $percent > 100) {
                throw new BusinessRuleException('invalid_percent', 'O percentual vai de 0,01% a 100%.', 422, [$field => ['Percentual inválido.']]);
            }

            return (int) round($base * $percent / 100, 0, PHP_ROUND_HALF_UP);
        }

        return (int) $discount['value'];
    }

    private function professionalFor(Tab $tab, ?string $id): Professional
    {
        $id ??= $tab->professional_id;
        $professional = $id === null ? null : (Availability::professionalsOf($tab->unit, $id)[0] ?? null);
        if ($professional === null) {
            throw new BusinessRuleException('professional_unavailable', 'Escolha um profissional ativo desta unidade.', 422, ['professional_id' => ['Profissional inválido.']]);
        }

        return $professional;
    }

    private function notEditable(Tab $tab): BusinessRuleException
    {
        return $tab->status === Tab::OPEN
            ? new BusinessRuleException('forbidden', 'Você não tem permissão para esta ação.', 403)
            : new BusinessRuleException('tab_not_open', 'A comanda está '.mb_strtolower(Tab::statusLabel($tab->status)).'. Reabra para alterar.', 409);
    }
}
