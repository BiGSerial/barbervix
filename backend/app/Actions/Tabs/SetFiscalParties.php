<?php

namespace App\Actions\Tabs;

use App\Audit\AuditLogger;
use App\Domain\Counterparties\CounterpartyRole;
use App\Exceptions\BusinessRuleException;
use App\Models\Counterparty;
use App\Models\Tab;
use Illuminate\Support\Facades\DB;

/**
 * Pagador e tomador fiscal da comanda (1.24a, contabil.md §1). O cliente atendido (beneficiário)
 * continua sendo o da comanda; quem paga e quem consta no documento fiscal podem ser outros.
 * Identificação é opcional: consumidor não identificado é admitido quando a operação permite.
 */
final class SetFiscalParties
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function __invoke(Tab $tab, ?string $payerId, ?string $taxTakerId): Tab
    {
        return DB::transaction(function () use ($tab, $payerId, $taxTakerId) {
            /** @var Tab $locked */
            $locked = Tab::query()->whereKey($tab->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === Tab::CANCELLED) {
                throw new BusinessRuleException('tab_cancelled', 'Comanda cancelada não recebe dados fiscais.', 409);
            }
            $payer = $payerId === null ? null : Counterparty::query()->where('status', 'active')->findOrFail($payerId);
            $taker = $taxTakerId === null ? null : Counterparty::query()->where('status', 'active')->findOrFail($taxTakerId);
            foreach ([[$payer, CounterpartyRole::Payer], [$taker, CounterpartyRole::TaxTaker]] as [$party, $role]) {
                if ($party !== null && ! $party->hasRole($role)) {
                    $party->roles = [...$party->roles, $role->value];
                    $party->save();
                }
            }
            $before = ['payer' => $locked->payer_counterparty_id, 'tax_taker' => $locked->tax_taker_counterparty_id];
            $locked->forceFill(['payer_counterparty_id' => $payer?->id, 'tax_taker_counterparty_id' => $taker?->id])->save();
            $this->audit->record('tab.fiscal_parties', $locked,
                ['payer' => $before['payer'] === null ? '(não identificado)' : 'identificado', 'tax_taker' => $before['tax_taker'] === null ? '(não identificado)' : 'identificado'],
                ['payer' => $payer->name ?? '(não identificado)', 'tax_taker' => $taker->name ?? '(não identificado)'], $locked->unit_id);

            return $locked;
        });
    }
}
