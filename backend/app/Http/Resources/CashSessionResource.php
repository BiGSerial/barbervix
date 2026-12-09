<?php

namespace App\Http\Resources;

use App\Domain\Cash\CashAccess;
use App\Domain\Cash\CashLedger;
use App\Domain\Tabs\TabAccess;
use App\Models\CashMovement;
use App\Models\CashSession;
use App\Models\CashSessionCount;
use App\Models\Payment;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CashSession */
final class CashSessionResource extends JsonResource
{
    /** Histórico: sem movimentos e pagamentos. */
    public bool $summary = false;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $access = app(CashAccess::class);
        // 1.22: quem vê as comandas da unidade abre a comanda de cada pagamento (mesma unidade do caixa).
        $tabs = app(TabAccess::class);
        $canOpenTabs = $tabs->canViewUnit($this->unit) && ! $tabs->ownOnly();
        $tz = $this->unit->timezone;
        $local = fn (?\DateTimeInterface $t, string $f = 'd/m H:i') => $t ? CarbonImmutable::instance($t)->setTimezone($tz)->format($f) : null;
        $showExpected = $access->canSeeExpected($this->resource);
        $counts = $this->status === CashSession::CLOSED ? $this->counts->sortBy('method_name')->values() : collect();

        $base = [
            'id' => $this->id,
            'unit' => ['id' => $this->unit->id, 'name' => $this->unit->name],
            'status' => $this->status,
            'status_label' => $this->status === CashSession::OPEN ? 'Aberto' : 'Fechado',
            'opened_by' => $this->opener?->name,
            'opened_label' => $local($this->opened_at),
            'opening_label' => Money::format($this->opening_cents),
            'closed_by' => $this->closer?->name,
            'closed_label' => $local($this->closed_at),
            'difference_cents' => $counts->sum('difference_cents'),
            'difference_label' => $this->status === CashSession::CLOSED ? Money::format((int) $counts->sum('difference_cents')) : null,
        ];
        if ($this->summary) {
            return $base;
        }

        return $base + [
            'movements' => $this->movements->map(fn (CashMovement $m) => [
                'id' => $m->id, 'kind' => $m->kind, 'kind_label' => $m->kind === 'supply' ? 'Reforço' : 'Sangria',
                'amount_label' => Money::format($m->amount_cents), 'reason' => $m->reason, 'by' => $m->author?->name, 'time' => $local($m->created_at, 'H:i'),
            ])->values()->all(),
            'payments' => $this->payments->map(fn (Payment $p) => [
                'id' => $p->id, 'kind' => $p->kind, 'tab' => ['id' => $p->tab_id, 'label' => '#'.$p->tab->number, 'name' => $p->tab->personName(), 'can_open' => $canOpenTabs],
                'method' => $p->method_name, 'amount_cents' => $p->amount_cents, 'amount_label' => Money::format($p->amount_cents),
                'change_label' => $p->change_cents > 0 ? Money::format($p->change_cents) : null, 'reference' => $p->reference,
                'reason' => $p->reason, 'by' => $p->author?->name, 'time' => $local($p->created_at, 'H:i'),
            ])->values()->all(),
            // Conferência cega (F17): sem o esperado para quem só opera o caixa aberto.
            'expected' => $showExpected && $this->status === CashSession::OPEN ? array_map(fn ($row) => [
                'method_id' => $row['method']->id, 'method' => $row['method']->name,
                'payments_label' => Money::format($row['payments_cents']), 'expected_cents' => $row['expected_cents'], 'expected_label' => Money::format($row['expected_cents']),
            ], CashLedger::expected($this->resource)) : null,
            'methods_to_count' => $this->status === CashSession::OPEN
                ? array_map(fn ($row) => ['id' => $row['method']->id, 'name' => $row['method']->name, 'kind' => $row['method']->kind], CashLedger::expected($this->resource))
                : [],
            'counts' => $counts->map(fn (CashSessionCount $c) => [
                'method' => $c->method_name, 'expected_label' => Money::format($c->expected_cents), 'informed_label' => Money::format($c->informed_cents),
                'difference_cents' => $c->difference_cents, 'difference_label' => Money::format($c->difference_cents), 'justification' => $c->justification,
            ])->all(),
            'allowed_actions' => $access->sessionActions($this->resource),
        ];
    }
}
