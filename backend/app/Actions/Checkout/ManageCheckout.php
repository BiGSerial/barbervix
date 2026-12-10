<?php

namespace App\Actions\Checkout;

use App\Actions\Cash\ManageCash;
use App\Audit\AuditLogger;
use App\Domain\Cash\CashAccess;
use App\Domain\Checkout\CheckoutProvider;
use App\Domain\Tabs\TabTotals;
use App\Exceptions\BusinessRuleException;
use App\Models\CheckoutAttempt;
use App\Models\PaymentMethod;
use App\Models\Tab;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cobrança externa (1.33a). O servidor calcula o valor, cria a ordem no provedor, consulta a situação
 * e só então baixa a comanda pelo mesmo caminho do caixa (`ManageCash::pay`), com pedido idempotente.
 * Nada que o navegador ou o cliente declarem conta como pagamento.
 */
final class ManageCheckout
{
    public function __construct(
        private readonly CheckoutProvider $provider,
        private readonly ManageCash $cash,
        private readonly CashAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    public function request(Tab $tab, int $version, string $channel, string $methodId): CheckoutAttempt
    {
        if (! $this->access->canOperate($tab->unit)) {
            throw new BusinessRuleException('forbidden', 'Você não tem permissão para operar o caixa.', 403);
        }
        if (! in_array($channel, $this->provider->channels(), true)) {
            throw new BusinessRuleException('checkout_channel_unavailable', 'Canal indisponível.', 422);
        }
        $method = PaymentMethod::query()->whereKey($methodId)->where('unit_id', $tab->unit_id)->where('active', true)->first();
        if ($method === null || ! in_array($method->kind, CheckoutAttempt::CHANNEL_KINDS[$channel], true)) {
            throw new BusinessRuleException('checkout_method_invalid', 'Forma de pagamento incompatível com o canal.', 422);
        }
        if (ManageCash::openSession($tab->unit) === null) {
            throw new BusinessRuleException('cash_closed', 'Abra o caixa antes de cobrar.', 409);
        }

        try {
            $attempt = DB::transaction(function () use ($tab, $version, $channel, $method) {
                $locked = Tab::query()->whereKey($tab->id)->lockForUpdate()->firstOrFail();
                if ($locked->version !== $version) {
                    throw new BusinessRuleException('tab_changed', 'Outra pessoa alterou esta comanda. Confira os dados atualizados.', 409);
                }
                if ($locked->status !== Tab::CLOSED) {
                    throw new BusinessRuleException('tab_not_payable', 'A comanda precisa estar aguardando pagamento.', 409);
                }
                $total = TabTotals::of($locked)->total;
                if ($total <= 0) {
                    throw new BusinessRuleException('checkout_zero', 'Comanda sem valor a cobrar.', 422);
                }
                $a = new CheckoutAttempt([
                    'unit_id' => $locked->unit_id, 'tab_id' => $locked->id, 'tab_version' => $locked->version, 'provider' => $this->provider->key(),
                    'environment' => $this->provider->environment(), 'channel' => $channel, 'payment_method_id' => $method->id, 'amount_cents' => $total,
                    'status' => CheckoutAttempt::PENDING, 'idempotency_key' => (string) Str::uuid7(), 'settle_request_id' => (string) Str::uuid7(),
                    'requested_by' => auth()->id(), 'expires_at' => now()->addMinutes((int) config('checkout.attempt_minutes')),
                ]);
                $a->save();
                $this->audit->record('checkout.requested', $a, null, ['tab' => $locked->number, 'channel' => $channel, 'amount_cents' => $total, 'provider' => $a->provider], $locked->unit_id);

                return $a;
            });
        } catch (UniqueConstraintViolationException) {
            throw new BusinessRuleException('checkout_in_progress', 'Já existe uma cobrança aguardando nesta comanda.', 409);
        }

        // Chamada ao provedor fora da transação; repetir usa a mesma chave de idempotência.
        try {
            $order = $this->provider->createOrder($attempt->idempotency_key, $attempt->amount_cents, $channel, 'comanda-'.$tab->number);
            $attempt->forceFill(['external_id' => $order['external_id'], 'provider_status' => $order['status']])->save();
        } catch (BusinessRuleException $e) {
            $attempt->forceFill(['status' => 'cancelled', 'exception_reason' => $e->getMessage(), 'finished_at' => now()])->save();
            throw $e;
        }

        return $attempt;
    }

    /** Consulta o provedor e aplica a situação. Aprovação baixa a comanda uma única vez. */
    public function refresh(CheckoutAttempt $attempt): CheckoutAttempt
    {
        if ($attempt->status !== CheckoutAttempt::PENDING || $attempt->external_id === null) {
            return $attempt;
        }
        $order = $this->provider->getOrder($attempt->external_id);
        if ($order === null) {
            return $this->finish($attempt, 'exception', null, 'Ordem não encontrada no provedor.');
        }
        $status = $this->provider->map($order['status']);
        if ($status === 'pending' && $attempt->expires_at->isPast()) {
            $status = $this->provider->map($this->provider->cancelOrder($attempt->external_id)); // pode ter sido paga no último instante
            if ($status === 'cancelled') {
                $status = 'expired';
            }
        }

        return match ($status) {
            'approved' => $this->settle($attempt, $order),
            'pending' => $attempt,
            default => $this->finish($attempt, $status, $order['status']),
        };
    }

    public function cancel(CheckoutAttempt $attempt): CheckoutAttempt
    {
        if ($attempt->status !== CheckoutAttempt::PENDING || $attempt->external_id === null) {
            throw new BusinessRuleException('invalid_transition', 'Esta cobrança não está pendente.', 409);
        }
        $after = $this->provider->map($this->provider->cancelOrder($attempt->external_id));

        // Se o provedor diz que já foi paga, vale a confirmação: baixa em vez de cancelar.
        return $after === 'cancelled' ? $this->finish($attempt, 'cancelled', 'canceled') : $this->refresh($attempt);
    }

    /** @param  array{status: string, amount_cents: int}  $order */
    private function settle(CheckoutAttempt $attempt, array $order): CheckoutAttempt
    {
        if ($order['amount_cents'] !== $attempt->amount_cents) {
            return $this->finish($attempt, 'exception', $order['status'], 'Valor confirmado diferente do pedido.');
        }
        $tab = Tab::query()->whereKey($attempt->tab_id)->firstOrFail();
        try {
            DB::transaction(function () use ($attempt, $tab) {
                $locked = CheckoutAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== CheckoutAttempt::PENDING) {
                    return;
                }
                $this->cash->pay($tab, $attempt->tab_version, $attempt->settle_request_id, [[
                    'method_id' => $attempt->payment_method_id, 'amount_cents' => $attempt->amount_cents,
                    'reference' => mb_substr((string) $attempt->external_id, 0, 20), // no simulador começa com SIM-
                ]]);
                $locked->forceFill(['status' => 'approved', 'provider_status' => 'approved', 'finished_at' => now()])->save();
                $this->audit->record('checkout.approved', $locked, ['status' => 'pending'], ['status' => 'approved', 'external_id' => $locked->external_id], $locked->unit_id);
            });
        } catch (BusinessRuleException $e) {
            // Pago no provedor, mas a comanda mudou ou o caixa fechou: não duplica receita, vai para revisão.
            return $this->finish($attempt, 'exception', $order['status'], 'Pagamento confirmado, mas não foi possível baixar a comanda: '.$e->getMessage());
        }

        return $attempt->refresh();
    }

    private function finish(CheckoutAttempt $attempt, string $status, ?string $providerStatus, ?string $reason = null): CheckoutAttempt
    {
        return DB::transaction(function () use ($attempt, $status, $providerStatus, $reason) {
            $locked = CheckoutAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== CheckoutAttempt::PENDING) {
                return $locked;
            }
            $locked->forceFill(['status' => $status, 'provider_status' => $providerStatus, 'exception_reason' => $reason !== null ? mb_substr($reason, 0, 200) : null, 'finished_at' => now()])->save();
            $this->audit->record('checkout.'.$status, $locked, ['status' => 'pending'], ['status' => $status, 'reason' => $reason], $locked->unit_id);

            return $locked;
        });
    }
}
