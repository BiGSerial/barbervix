<?php

namespace App\Http\Resources;

use App\Actions\Cash\ManageCash;
use App\Domain\Access\Permission;
use App\Domain\Agenda\Availability;
use App\Domain\Cash\CashAccess;
use App\Domain\Tabs\TabAccess;
use App\Domain\Tabs\TabTotals;
use App\Models\Payment;
use App\Models\Service;
use App\Models\Tab;
use App\Models\TabItem;
use App\Models\Visit;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Tab */
final class TabResource extends JsonResource
{
    /** Lista: sem itens nem tempos. */
    public bool $summary = false;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $access = app(TabAccess::class);
        $tz = $this->unit->timezone;
        $totals = TabTotals::of($this->resource);
        $local = fn (?\DateTimeInterface $t) => $t ? CarbonImmutable::instance($t)->setTimezone($tz) : null;
        $visit = $this->visit;

        $base = [
            'id' => $this->id,
            'number' => $this->number,
            'label' => '#'.$this->number,
            'status' => $this->status,
            'status_label' => Tab::statusLabel($this->status),
            'name' => $this->personName(),
            'client' => $this->client ? ['id' => $this->client->id, 'name' => $this->client->name] : null,
            // 1.24a: quem recebe o serviço (cliente), quem paga e o tomador do documento fiscal podem ser distintos.
            'fiscal_parties' => [
                'payer' => $this->relationLoaded('payer') && $this->payer ? ['id' => $this->payer->id, 'name' => $this->payer->name, 'tax_id_masked' => $this->payer->maskedTaxId()] : null,
                'tax_taker' => $this->relationLoaded('taxTaker') && $this->taxTaker ? ['id' => $this->taxTaker->id, 'name' => $this->taxTaker->name, 'tax_id_masked' => $this->taxTaker->maskedTaxId(),
                    'kind' => $this->taxTaker->kind, 'fiscal_address_complete' => $this->taxTaker->hasFiscalAddress()] : null,
                'can_edit' => $this->status !== Tab::CANCELLED && app(TabAccess::class)->canManage($this->unit) && app(TenantContext::class)->can(Permission::CounterpartiesManage),
            ],
            'professional' => $this->professional ? ['id' => $this->professional->id, 'name' => $this->professional->display_name] : null,
            'unit' => ['id' => $this->unit->id, 'name' => $this->unit->name],
            'date' => $this->business_date->toDateString(),
            'kind_label' => $this->appointment_id ? 'Agendado' : 'Encaixe',
            'items_count' => $this->items->count(),
            'total_cents' => $totals->total,
            'total_label' => Money::format($totals->total),
            'opened_time' => $local($this->created_at)?->format('H:i'),
        ];
        if ($this->summary) {
            return $base;
        }

        $itemActions = $access->itemActions($this->resource);
        $started = $local($visit->started_at);
        $finished = $local($visit->finished_at);
        $checkedIn = $local($visit->checked_in_at);

        return $base + [
            'version' => $this->version,
            'items' => $this->items->map(fn (TabItem $i) => [
                'id' => $i->id,
                'service_id' => $i->service_id,
                'product_id' => $i->product_id,
                'kind' => $i->kind,
                'kind_label' => $i->isProduct() ? 'Produto' : 'Serviço',
                'name' => $i->name,
                'quantity' => $i->quantity,
                'price_label' => Money::format($i->price_cents),
                'gross_cents' => $i->grossCents(),
                'gross_label' => Money::format($i->grossCents()),
                'discount_cents' => $i->courtesy ? $i->grossCents() : $i->discount_cents,
                'discount_label' => $i->courtesy ? 'Cortesia' : ($i->discount_cents > 0 ? '− '.Money::format($i->discount_cents) : null),
                'courtesy' => $i->courtesy,
                'adjust_reason' => $i->adjust_reason,
                'net_cents' => $i->netCents(),
                'final_cents' => $totals->finalByItem[$i->id] ?? 0,
                'final_label' => Money::format($totals->finalByItem[$i->id] ?? 0),
                'professional' => $i->professional ? ['id' => $i->professional->id, 'name' => $i->professional->display_name] : null,
                'allowed_actions' => $itemActions,
            ])->values()->all(),
            'totals' => $totals->toArray() + [
                'gross_label' => Money::format($totals->gross),
                'item_discounts_label' => Money::format($totals->itemDiscounts),
                'courtesies_label' => Money::format($totals->courtesies),
                'subtotal_label' => Money::format($totals->subtotal),
                'discount_label' => Money::format($totals->discount),
                'surcharge_label' => Money::format($totals->surcharge),
                'total_label' => Money::format($totals->total),
            ],
            'discount_reason' => $this->discount_reason,
            'surcharge_reason' => $this->surcharge_reason,
            'times' => [
                'checked_in' => $checkedIn?->format('H:i'),
                'called' => $local($visit->called_at)?->format('H:i'),
                'started' => $started?->format('H:i'),
                'finished' => $finished?->format('H:i'),
                'waiting_min' => $checkedIn && $started ? (int) $checkedIn->diffInMinutes($started) : null,
                'duration_min' => $started ? (int) $started->diffInMinutes($finished ?? CarbonImmutable::now()) : null,
                'in_progress' => $started !== null && $finished === null,
            ],
            'visit_status_label' => Visit::statusLabel($visit->status),
            'cancel_reason' => $this->cancel_reason,
            'allowed_actions' => $actions = array_merge($access->actions($this->resource),
                app(CashAccess::class)->tabActions($this->resource, ManageCash::openSession($this->unit))),
            'paid_label' => $this->paid_at ? CarbonImmutable::instance($this->paid_at)->setTimezone($tz)->format('d/m H:i') : null,
            'payments' => $this->relationLoaded('payments') ? $this->payments->map(fn (Payment $p) => [
                'id' => $p->id, 'kind' => $p->kind, 'kind_label' => match ($p->kind) {
                    'payment' => 'Pagamento', 'receipt' => 'Recebimento de fiado', default => 'Estorno'
                },
                'method' => $p->method_name, 'amount_label' => Money::format($p->amount_cents),
                'change_label' => $p->change_cents > 0 ? Money::format($p->change_cents) : null, 'reference' => $p->reference,
                'reason' => $p->reason, 'by' => $p->author?->name, 'time' => $local($p->created_at)?->format('d/m H:i'),
            ])->values()->all() : [],
            // Opções para lançar serviço: só o que a unidade oferece hoje, com o preço que será congelado.
            'options' => in_array('add_item', $actions, true) ? self::options($this->resource) : null,
        ];
    }

    /** @return array{services: list<array{id: string, name: string, price_label: string}>, professionals: list<array{id: string, name: string}>} */
    private static function options(Tab $tab): array
    {
        $services = Service::query()->where('status', 'active')
            ->join('service_unit', 'service_unit.service_id', '=', 'services.id')->where('service_unit.unit_id', $tab->unit_id)
            ->orderBy('services.name')->get(['services.id', 'services.name', 'services.price_cents', 'service_unit.price_cents as unit_price']);

        return [
            'services' => array_values($services->map(fn ($sv) => [
                'id' => (string) $sv->id, 'name' => (string) $sv->name,
                'price_label' => Money::format($sv->getAttribute('unit_price') === null ? (int) $sv->price_cents : (int) $sv->getAttribute('unit_price')),
            ])->all()),
            'professionals' => array_map(fn ($p) => ['id' => $p->id, 'name' => $p->display_name], Availability::professionalsOf($tab->unit)),
        ];
    }
}
