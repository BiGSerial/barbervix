<?php

namespace App\Actions\Platform;

use App\Domain\Billing\BillingStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Platform\PlatformAdmin;
use App\Support\Tenancy\Tenancy;
use Carbon\CarbonImmutable;

/**
 * 1.38 (F): cobranças mensais das barbearias. Registro manual do pagamento; nenhum pagamento real
 * passa por aqui (AGENTS, item 5).
 */
final class ManageInvoices
{
    /**
     * F1, F2: cobrança do mês de uma assinatura; não duplica. Null quando não há o que cobrar
     * (antes do início ou valor zero).
     */
    public function generate(Subscription $subscription, CarbonImmutable $month, ?User $actor = null): ?Invoice
    {
        $period = $month->startOfMonth();
        $subscription->loadMissing('plan');
        if ($period->lessThan(CarbonImmutable::parse($subscription->starts_on->toDateString())) || $subscription->monthlyCents() <= 0) {
            return null;
        }
        $existing = Invoice::query()->where('organization_id', $subscription->organization_id)->where('period', $period->toDateString())->first();
        if ($existing !== null) {
            return $existing;
        }
        $invoice = Invoice::query()->create([
            'organization_id' => $subscription->organization_id,
            'period' => $period->toDateString(),
            'plan_name' => $subscription->plan->name,
            'amount_cents' => $subscription->monthlyCents(),
            'due_on' => $period->setDay(min($subscription->billing_day, $period->daysInMonth))->toDateString(),
            'status' => Invoice::OPEN,
        ]);
        PlatformAdmin::audit($actor, 'platform.invoice_generated', $subscription->organization_id, [
            'periodo' => $period->format('Y-m'), 'valor_centavos' => $invoice->amount_cents, 'manual' => $actor !== null,
        ]);

        return $invoice;
    }

    /** F7 (manual): gerar a cobrança do mês corrente de uma barbearia. */
    public function generateCurrent(User $actor, Organization $organization): Invoice
    {
        DeleteOrganization::assertOpen($organization);
        $subscription = Subscription::query()->where('organization_id', $organization->id)->first()
            ?? throw new BusinessRuleException('no_subscription', 'Esta barbearia ainda não tem plano. Escolha o plano primeiro.', 409);

        return $this->generate($subscription, BillingStatus::today(), $actor)
            ?? throw new BusinessRuleException('nothing_to_bill', 'Nada a cobrar neste mês: a cobrança começa depois ou o valor é zero.', 409);
    }

    /** F4. */
    public function pay(User $actor, Invoice $invoice, string $paidOn, string $method, ?string $reference): Invoice
    {
        return $this->transition($invoice, Invoice::OPEN, 'invoice_not_open', 'Esta cobrança não está em aberto.', function (Invoice $i) use ($actor, $paidOn, $method, $reference) {
            $i->forceFill(['status' => Invoice::PAID, 'paid_on' => $paidOn, 'method' => $method, 'reference' => $reference !== null && trim($reference) !== '' ? trim($reference) : null])->save();
            PlatformAdmin::audit($actor, 'platform.invoice_paid', $i->organization_id, [
                'periodo' => $i->period->format('Y-m'), 'valor_centavos' => $i->amount_cents, 'forma' => $method, 'pago_em' => $paidOn,
            ]);
        });
    }

    /** F5. */
    public function reopen(User $actor, Invoice $invoice, string $reason): Invoice
    {
        return $this->transition($invoice, Invoice::PAID, 'invoice_not_paid', 'Esta cobrança não está paga.', function (Invoice $i) use ($actor, $reason) {
            $i->forceFill(['status' => Invoice::OPEN, 'paid_on' => null, 'method' => null, 'reference' => null])->save();
            PlatformAdmin::audit($actor, 'platform.invoice_reopened', $i->organization_id, ['periodo' => $i->period->format('Y-m'), 'motivo' => $reason]);
        });
    }

    /** F6. */
    public function void(User $actor, Invoice $invoice, string $reason): Invoice
    {
        return $this->transition($invoice, Invoice::OPEN, 'invoice_not_open', 'Só dá para cancelar cobrança em aberto. Se estiver paga, desfaça o pagamento antes.', function (Invoice $i) use ($actor, $reason) {
            $i->forceFill(['status' => Invoice::VOID, 'void_reason' => $reason])->save();
            PlatformAdmin::audit($actor, 'platform.invoice_voided', $i->organization_id, ['periodo' => $i->period->format('Y-m'), 'valor_centavos' => $i->amount_cents, 'motivo' => $reason]);
        });
    }

    /** @param  callable(Invoice): void  $apply */
    private function transition(Invoice $invoice, string $from, string $code, string $message, callable $apply): Invoice
    {
        return Tenancy::centralDb()->transaction(function () use ($invoice, $from, $code, $message, $apply) {
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if ($locked->status !== $from) {
                throw new BusinessRuleException($code, $message, 409);
            }
            $apply($locked);

            return $locked;
        });
    }
}
