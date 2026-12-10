<?php

namespace App\Actions\Checkout;

use App\Actions\Cash\ManageCash;
use App\Audit\AuditLogger;
use App\Domain\Checkout\CheckoutProvider;
use App\Domain\Checkout\CheckoutProviders;
use App\Domain\Checkout\MercadoPago\MercadoPagoCheckoutProvider;
use App\Domain\Checkout\OrderRequest;
use App\Domain\Tabs\TabTotals;
use App\Exceptions\BusinessRuleException;
use App\Models\CheckoutAttempt;
use App\Models\PaymentMethod;
use App\Models\PaymentTerminal;
use App\Models\PaymentUnitBinding;
use App\Models\Tab;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cobrança externa (1.33). O servidor calcula o valor, reserva a maquininha (fila FIFO por unidade,
 * uma cobrança por terminal), cria a ordem no provedor fora de transação, consulta a situação e só
 * então baixa a comanda pelo mesmo caminho do caixa (`ManageCash::pay`), com pedido idempotente.
 * Nada que o navegador, o cliente ou o corpo de um webhook declarem conta como pagamento.
 */
final class ManageCheckout
{
    public function __construct(
        private readonly CheckoutProviders $providers,
        private readonly ManageCash $cash,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  string  $origin  staff (balcão) | customer (autoatendimento)
     */
    public function request(Tab $tab, int $version, string $channel, ?string $methodId, string $origin = 'staff', ?string $payerEmail = null): CheckoutAttempt
    {
        $provider = $this->providers->current() ?? throw new BusinessRuleException('checkout_unavailable', 'Cobrança externa indisponível: nenhuma operadora conectada.', 503);
        if (! in_array($channel, $provider->channels(), true)) {
            throw new BusinessRuleException('checkout_channel_unavailable', 'Canal indisponível.', 422);
        }
        $method = self::method($tab->unit_id, $channel, $methodId);
        if (ManageCash::openSession($tab->unit) === null) {
            throw new BusinessRuleException('cash_closed', 'Abra o caixa antes de cobrar.', 409);
        }
        if ($channel === 'pix' && $provider->key() !== 'simulator' && ($payerEmail === null || ! filter_var($payerEmail, FILTER_VALIDATE_EMAIL))) {
            throw new BusinessRuleException('validation_failed', 'Informe um e-mail para o Pix.', 422, ['payer_email' => ['O Mercado Pago exige e-mail do pagador no Pix.']]);
        }

        try {
            $attempt = DB::transaction(function () use ($tab, $version, $channel, $method, $origin, $provider, $payerEmail) {
                $locked = Tab::query()->whereKey($tab->id)->lockForUpdate()->firstOrFail();
                if ($locked->version !== $version) {
                    throw new BusinessRuleException('tab_changed', 'A comanda mudou. Confira os dados atualizados.', 409);
                }
                if ($locked->status !== Tab::CLOSED) {
                    throw new BusinessRuleException('tab_not_payable', 'A comanda precisa estar aguardando pagamento.', 409);
                }
                $total = TabTotals::of($locked)->total;
                if ($total <= 0) {
                    throw new BusinessRuleException('checkout_zero', 'Comanda sem valor a cobrar.', 422);
                }
                $a = new CheckoutAttempt([
                    'unit_id' => $locked->unit_id, 'tab_id' => $locked->id, 'tab_version' => $locked->version, 'provider' => $provider->key(),
                    'environment' => $provider->environment(), 'channel' => $channel, 'payment_method_id' => $method->id, 'amount_cents' => $total,
                    'account_id' => $provider instanceof MercadoPagoCheckoutProvider ? $provider->account()->id : null, 'origin' => $origin,
                    'status' => CheckoutAttempt::PENDING, 'idempotency_key' => (string) Str::uuid7(), 'settle_request_id' => (string) Str::uuid7(),
                    'requested_by' => auth()->id(), 'expires_at' => now()->addMinutes((int) config('checkout.attempt_minutes')),
                    'payer_email' => $channel === 'pix' && $provider->key() !== 'simulator' ? $payerEmail : null,
                ]);
                $a->save();
                if ($provider->usesTerminal($channel)) {
                    $terminal = self::reserveTerminal($a);
                    // sem maquininha livre: entra na fila da unidade, por ordem de chegada
                    // com maquininha reservada, o cliente ainda confirma presença (fica "na fila" até ready())
                    $a->forceFill($terminal === null ? ['status' => CheckoutAttempt::QUEUED]
                        : ['terminal_id' => $terminal->id, 'status' => $origin === 'customer' ? CheckoutAttempt::QUEUED : CheckoutAttempt::PENDING])->save();
                }
                $this->audit->record('checkout.requested', $a, null, ['tab' => $locked->number, 'channel' => $channel, 'amount_cents' => $total,
                    'provider' => $a->provider, 'origin' => $origin, 'queued' => $a->status === CheckoutAttempt::QUEUED], $locked->unit_id);

                return $a;
            });
        } catch (UniqueConstraintViolationException) {
            throw new BusinessRuleException('checkout_in_progress', 'Já existe uma cobrança em andamento nesta comanda.', 409);
        }

        // cliente no autoatendimento confirma presença na maquininha antes do envio (ready())
        if ($attempt->status === CheckoutAttempt::PENDING) {
            $this->submit($attempt, $provider);
        }

        return $attempt->refresh();
    }

    /** Autoatendimento: o cliente está na maquininha reservada para ele; agora a ordem é enviada. */
    public function ready(CheckoutAttempt $attempt): CheckoutAttempt
    {
        if ($attempt->terminal_id === null || $attempt->status !== CheckoutAttempt::QUEUED || $attempt->external_id !== null) {
            throw new BusinessRuleException('invalid_transition', 'Não há maquininha reservada esperando você.', 409);
        }
        $attempt->forceFill(['status' => CheckoutAttempt::PENDING])->save();
        $provider = $this->providers->forAttempt($attempt) ?? throw new BusinessRuleException('provider_disconnected', 'Operadora desconectada.', 409);
        $this->submit($attempt, $provider);

        return $attempt->refresh();
    }

    /** Cria a ordem (fora de transação). Falha de rede → "unknown", repetida depois com a mesma chave. */
    private function submit(CheckoutAttempt $attempt, CheckoutProvider $provider): void
    {
        $terminal = $attempt->terminal_id !== null ? PaymentTerminal::query()->whereKey($attempt->terminal_id)->first() : null;
        $pos = $attempt->channel === 'qr' ? PaymentUnitBinding::query()->where('unit_id', $attempt->unit_id)->value('external_pos_id') : null;
        if ($attempt->channel === 'qr' && $pos === null && $provider->key() !== 'simulator') {
            $this->finish($attempt, 'cancelled', null, 'Unidade sem caixa (POS) cadastrado na operadora.');
            throw new BusinessRuleException('checkout_channel_unavailable', 'A unidade ainda não tem caixa ligado ao Mercado Pago.', 409);
        }
        $tabNumber = Tab::query()->whereKey($attempt->tab_id)->value('number');
        // Pedido idêntico em toda repetição (mesma chave de idempotência exige o mesmo corpo na operadora)
        $request = new OrderRequest($attempt->idempotency_key, $attempt->id, $attempt->amount_cents, $attempt->channel, 'Comanda '.$tabNumber,
            (int) config('checkout.attempt_minutes') * 60, $terminal?->external_id, is_string($pos) ? $pos : null, $attempt->payer_email);
        // "unknown" ANTES da chamada: se o processo cair no meio, a conciliação repete com a mesma chave
        $attempt->forceFill(['status' => CheckoutAttempt::UNKNOWN, 'submitted_at' => now()])->save();
        try {
            $order = $provider->createOrder($request);
        } catch (ConnectionException) {
            $attempt->forceFill(['status' => CheckoutAttempt::UNKNOWN, 'exception_reason' => 'Sem resposta da operadora ao criar a ordem; consultando.'])->save();

            return;
        } catch (BusinessRuleException $e) {
            // conflito de idempotência: pode existir ordem na operadora → revisão, nunca "cancelada" às cegas
            $this->finish($attempt, $e->errorCode === 'provider_idempotency_conflict' ? 'exception' : 'cancelled', null, $e->getMessage());
            throw $e;
        }
        $attempt->forceFill(['status' => CheckoutAttempt::PENDING, 'external_id' => $order['external_id'], 'provider_status' => $order['status'],
            'qr_data' => $order['qr_data'] ?? null, 'payer_email' => null, 'exception_reason' => null])->save();
        if ($provider instanceof MercadoPagoCheckoutProvider) {
            app(ManagePaymentAccount::class)->claimRoute('order', $order['external_id'], $attempt->organization_id);
        }
        if ($terminal !== null) {
            $terminal->forceFill(['status' => 'busy', 'reserved_until' => null])->save();
        }
    }

    /** Consulta o provedor e aplica a situação. Aprovação baixa a comanda uma única vez. */
    public function refresh(CheckoutAttempt $attempt): CheckoutAttempt
    {
        if (! $attempt->isOpen()) {
            return $attempt;
        }
        $provider = $this->providers->forAttempt($attempt);
        if ($provider === null) {
            return $attempt;
        }
        if ($attempt->status === CheckoutAttempt::QUEUED) {
            return $this->expireQueued($attempt); // na fila ou maquininha reservada esperando o cliente
        }
        if ($attempt->external_id === null) {
            // criação sem resposta: repetir com a mesma chave devolve a mesma ordem (idempotência da operadora)
            if ($attempt->status === CheckoutAttempt::UNKNOWN) {
                try {
                    $this->submit($attempt, $provider);
                } catch (BusinessRuleException) {
                    // já finalizada como cancelada em submit()
                }
            }

            return $attempt->refresh();
        }
        try {
            $order = $provider->getOrder($attempt->external_id);
        } catch (ConnectionException) {
            $attempt->forceFill(['checked_at' => now(), 'checks' => $attempt->checks + 1])->save();

            return $attempt;
        }
        $attempt->forceFill(['checked_at' => now(), 'checks' => $attempt->checks + 1])->save();
        if ($order === null) {
            return $this->finish($attempt, 'exception', null, 'Ordem não encontrada no provedor.');
        }
        if ($order['status'] === 'mismatch' || (($order['reference'] ?? null) !== null && $order['reference'] !== $attempt->id && $provider->key() !== 'simulator')) {
            return $this->finish($attempt, 'exception', $order['status'], 'A ordem consultada não pertence a esta conta ou a esta cobrança.');
        }
        $status = $provider->map($order['status']);
        if ($status === 'pending' && $attempt->expires_at->isPast()) {
            try {
                $status = $provider->map($provider->cancelOrder($attempt->external_id, (string) Str::uuid7())); // pode ter sido paga no último instante
            } catch (ConnectionException) {
                return $attempt;
            }
            if ($status === 'cancelled') {
                $status = 'expired';
            }
        }

        return match ($status) {
            'approved' => $this->settle($attempt, $order),
            'pending' => $attempt,
            'refunded' => $this->finish($attempt, 'exception', $order['status'], 'Ordem devolvida na operadora: registre o estorno pelo caixa.'),
            default => $this->finish($attempt, $status, $order['status']),
        };
    }

    public function cancel(CheckoutAttempt $attempt): CheckoutAttempt
    {
        if (! $attempt->isOpen()) {
            throw new BusinessRuleException('invalid_transition', 'Esta cobrança não está em andamento.', 409);
        }
        if ($attempt->external_id === null && $attempt->status !== CheckoutAttempt::UNKNOWN) {
            return $this->finish($attempt, 'cancelled', null); // na fila ou reservada: nada foi enviado
        }
        if ($attempt->external_id === null) {
            $this->refresh($attempt); // resolver a criação antes de cancelar
            $attempt->refresh();
            if ($attempt->external_id === null) {
                throw new BusinessRuleException('checkout_unknown', 'Sem resposta da operadora. Tente de novo em instantes.', 409);
            }
        }
        $provider = $this->providers->forAttempt($attempt) ?? throw new BusinessRuleException('provider_disconnected', 'Operadora desconectada.', 409);
        try {
            $after = $provider->map($provider->cancelOrder((string) $attempt->external_id, (string) Str::uuid7()));
        } catch (ConnectionException) {
            throw new BusinessRuleException('provider_unavailable', 'Operadora sem resposta. Tente de novo.', 503);
        }

        // Se o provedor diz que já foi paga, vale a confirmação; pedido na maquininha só termina quando a operadora confirmar.
        return $after === 'cancelled' ? $this->finish($attempt, 'cancelled', 'canceled') : $this->refresh($attempt);
    }

    /** @param  array{status: string, amount_cents: int, method_type?: string|null, payment_id?: string|null}  $order */
    private function settle(CheckoutAttempt $attempt, array $order): CheckoutAttempt
    {
        if ($order['amount_cents'] !== $attempt->amount_cents) {
            return $this->finish($attempt, 'exception', $order['status'], 'Valor confirmado diferente do pedido.');
        }
        $tab = Tab::query()->whereKey($attempt->tab_id)->firstOrFail();
        $methodId = $attempt->payment_method_id;
        $kind = CheckoutAttempt::PROVIDER_KINDS[$order['method_type'] ?? ''] ?? null;
        if ($kind !== null) {
            // forma efetivamente usada (crédito vira a receber do cartão, como no caixa)
            $methodId = PaymentMethod::query()->where('unit_id', $attempt->unit_id)->where('active', true)->where('kind', $kind)->orderBy('position')->value('id') ?? $methodId;
        }
        try {
            DB::transaction(function () use ($attempt, $tab, $methodId, $order) {
                $locked = CheckoutAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
                if (! $locked->isOpen()) {
                    return;
                }
                $this->cash->pay($tab, $attempt->tab_version, $attempt->settle_request_id, [[
                    'method_id' => $methodId, 'amount_cents' => $attempt->amount_cents,
                    'reference' => mb_substr((string) ($order['payment_id'] ?? $attempt->external_id), 0, 20),
                ]], confirmedByProvider: true);
                $locked->forceFill(['status' => 'approved', 'provider_status' => $order['status'], 'external_payment_id' => $order['payment_id'] ?? null,
                    'payment_method_id' => $methodId, 'qr_data' => null, 'finished_at' => now()])->save();
                $this->audit->record('checkout.approved', $locked, ['status' => 'pending'], ['status' => 'approved', 'external_id' => $locked->external_id], $locked->unit_id);
                $this->release($locked);
            });
        } catch (BusinessRuleException $e) {
            // Pago na operadora, mas a comanda mudou ou o caixa fechou: não duplica receita, vai para revisão.
            return $this->finish($attempt, 'exception', $order['status'], 'Pagamento confirmado, mas não foi possível baixar a comanda: '.$e->getMessage());
        }
        $this->advance($attempt->unit_id);

        return $attempt->refresh();
    }

    private function finish(CheckoutAttempt $attempt, string $status, ?string $providerStatus, ?string $reason = null): CheckoutAttempt
    {
        $result = DB::transaction(function () use ($attempt, $status, $providerStatus, $reason) {
            $locked = CheckoutAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isOpen()) {
                return $locked;
            }
            $before = $locked->status;
            $locked->forceFill(['status' => $status, 'provider_status' => $providerStatus, 'qr_data' => null, 'payer_email' => null,
                'exception_reason' => $reason !== null ? mb_substr($reason, 0, 200) : null, 'finished_at' => now()])->save();
            $this->audit->record('checkout.'.$status, $locked, ['status' => $before], ['status' => $status, 'reason' => $reason], $locked->unit_id);
            $this->release($locked);

            return $locked;
        });
        $this->advance($attempt->unit_id);

        return $result;
    }

    /** Fila da unidade: a próxima tentativa recebe a maquininha livre. Balcão envia já; cliente confirma presença. */
    public function advance(string $unitId): void
    {
        $next = CheckoutAttempt::query()->where('unit_id', $unitId)->where('status', CheckoutAttempt::QUEUED)->whereNull('terminal_id')->orderBy('created_at')->get();
        foreach ($next as $attempt) {
            $reserved = DB::transaction(function () use ($attempt) {
                $locked = CheckoutAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== CheckoutAttempt::QUEUED || $locked->terminal_id !== null) {
                    return null;
                }
                $terminal = self::reserveTerminal($locked);
                if ($terminal === null) {
                    return null;
                }
                $locked->forceFill(['terminal_id' => $terminal->id, 'expires_at' => now()->addMinutes((int) config('checkout.attempt_minutes'))]
                    + ($locked->origin === 'staff' ? ['status' => CheckoutAttempt::PENDING] : []))->save();

                return $locked;
            });
            if ($reserved === null) {
                return; // sem terminal livre: os demais continuam esperando
            }
            if ($reserved->origin === 'staff') {
                $provider = $this->providers->forAttempt($reserved);
                if ($provider !== null) {
                    try {
                        $this->submit($reserved, $provider);
                    } catch (BusinessRuleException) {
                        // já finalizada em submit(); segue a fila
                    }
                }
            }
        }
    }

    /** Fila: cliente que não chegou à maquininha a tempo perde a vez; espera longa demais expira. */
    private function expireQueued(CheckoutAttempt $attempt): CheckoutAttempt
    {
        $terminal = $attempt->terminal_id !== null ? PaymentTerminal::query()->whereKey($attempt->terminal_id)->first() : null;
        if ($terminal !== null && $terminal->reserved_until !== null && $terminal->reserved_until->isPast()) {
            return $this->finish($attempt, 'expired', null, 'O cliente não confirmou presença na maquininha a tempo.');
        }
        if ($terminal === null && $attempt->created_at->lt(now()->subMinutes(30))) {
            return $this->finish($attempt, 'expired', null, 'Tempo de fila esgotado.');
        }

        return $attempt;
    }

    /** Reserva exclusiva de uma maquininha livre da unidade (SKIP LOCKED: dois pedidos nunca pegam a mesma). */
    private static function reserveTerminal(CheckoutAttempt $attempt): ?PaymentTerminal
    {
        $terminal = PaymentTerminal::query()->where('unit_id', $attempt->unit_id)->where('account_id', $attempt->account_id)
            ->where('status', 'available')->whereNull('current_attempt_id')->orderBy('label')->lock('FOR UPDATE SKIP LOCKED')->first();
        if ($terminal === null) {
            return null;
        }
        $terminal->forceFill(['status' => 'reserved', 'current_attempt_id' => $attempt->id,
            'reserved_until' => now()->addSeconds((int) config('checkout.terminal_reservation_seconds'))])->save();

        return $terminal;
    }

    private function release(CheckoutAttempt $attempt): void
    {
        PaymentTerminal::query()->where('current_attempt_id', $attempt->id)->update(['status' => 'available', 'current_attempt_id' => null, 'reserved_until' => null]);
    }

    private static function method(string $unitId, string $channel, ?string $methodId): PaymentMethod
    {
        $query = PaymentMethod::query()->where('unit_id', $unitId)->where('active', true)->whereIn('kind', CheckoutAttempt::CHANNEL_KINDS[$channel] ?? []);
        // autoatendimento: o servidor escolhe a forma do canal; a usada de fato vem da operadora na aprovação
        $method = $methodId !== null ? $query->whereKey($methodId)->first() : $query->orderByRaw("kind = 'pix' desc")->orderBy('position')->first();
        if ($method === null) {
            throw new BusinessRuleException('checkout_method_invalid', 'Forma de pagamento incompatível com o canal.', 422);
        }

        return $method;
    }
}
