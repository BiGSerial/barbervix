<?php

namespace App\Domain\Checkout\MercadoPago;

use App\Actions\Checkout\ManagePaymentAccount;
use App\Domain\Checkout\CheckoutProvider;
use App\Domain\Checkout\OrderRequest;
use App\Exceptions\BusinessRuleException;
use App\Models\PaymentProviderAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * Orders API do Mercado Pago (Point, QR dinâmico e Pix online) na conta do estabelecimento.
 * Payload sem marketplace_fee, split ou qualquer campo de repasse. A aprovação só vale depois de
 * conferir conta (user_id), moeda, valor e referência na consulta autenticada (getOrder).
 */
final class MercadoPagoCheckoutProvider implements CheckoutProvider
{
    public function __construct(
        private readonly PaymentProviderAccount $account,
        private readonly MercadoPagoClient $client,
        private readonly ManagePaymentAccount $accounts,
    ) {}

    public function key(): string
    {
        return ManagePaymentAccount::PROVIDER;
    }

    public function environment(): string
    {
        return $this->account->environment;
    }

    public function account(): PaymentProviderAccount
    {
        return $this->account;
    }

    public function channels(): array
    {
        return array_map('strval', array_keys(array_filter((array) config('checkout.mercadopago.channels'))));
    }

    public function usesTerminal(string $channel): bool
    {
        return $channel === 'point';
    }

    public function createOrder(OrderRequest $r): array
    {
        $amount = self::money($r->amountCents);
        $body = match ($r->channel) {
            'point' => ['type' => 'point', 'external_reference' => $r->reference, 'description' => mb_substr($r->description, 0, 150),
                'expiration_time' => 'PT'.max(30, min(10800, $r->expiresInSeconds)).'S',
                'transactions' => ['payments' => [['amount' => $amount]]],
                'config' => ['point' => ['terminal_id' => (string) $r->terminalId, 'print_on_terminal' => 'no_ticket']]],
            'qr' => ['type' => 'qr', 'external_reference' => $r->reference, 'description' => mb_substr($r->description, 0, 150), 'total_amount' => $amount,
                'expiration_time' => 'PT'.max(30, $r->expiresInSeconds).'S',
                'config' => ['qr' => ['external_pos_id' => (string) $r->externalPosId, 'mode' => 'dynamic']],
                'transactions' => ['payments' => [['amount' => $amount]]],
                'items' => [['title' => mb_substr($r->description, 0, 150), 'unit_price' => $amount, 'quantity' => 1, 'unit_measure' => 'unit']]],
            'pix' => ['type' => 'online', 'external_reference' => $r->reference, 'processing_mode' => 'automatic', 'total_amount' => $amount,
                'payer' => ['email' => (string) $r->payerEmail],
                'transactions' => ['payments' => [['amount' => $amount, 'payment_method' => ['id' => 'pix', 'type' => 'bank_transfer'],
                    'expiration_time' => 'PT'.max(1800, $r->expiresInSeconds).'S']]]],
            default => throw new BusinessRuleException('checkout_channel_unavailable', 'Canal indisponível.', 422),
        };
        $res = $this->client->createOrder($this->token(), $r->idempotencyKey, $body);
        if ($res->status() === 409 && MercadoPagoClient::code($res) === 'already_queued_order_for_terminal') {
            throw new BusinessRuleException('terminal_busy', 'A maquininha já tem uma cobrança na fila do Mercado Pago.', 409);
        }
        if ($res->status() === 409 && MercadoPagoClient::code($res) === 'idempotency_key_already_used') {
            throw new BusinessRuleException('provider_idempotency_conflict', 'A operadora recusou a repetição do pedido: confira a cobrança no painel do Mercado Pago.', 409);
        }
        if ($res->status() >= 500 || $res->status() === 423 || $res->status() === 429) {
            throw new ConnectionException('provider_unavailable:'.$res->status()); // repetir com a mesma chave
        }
        if (! $res->successful() || ! is_string($res->json('id'))) {
            throw new BusinessRuleException('provider_rejected', 'O Mercado Pago recusou a cobrança ('.MercadoPagoClient::code($res).').', 422);
        }
        $qr = match ($r->channel) {
            'qr' => $res->json('type_response.qr_data'),
            'pix' => $res->json('transactions.payments.0.payment_method.qr_code'),
            default => null,
        };

        return ['external_id' => (string) $res->json('id'), 'status' => (string) $res->json('status'), 'qr_data' => is_string($qr) ? $qr : null];
    }

    public function getOrder(string $externalId): ?array
    {
        $res = $this->client->getOrder($this->token(), $externalId);
        if ($res->status() === 404) {
            return null;
        }
        if (! $res->successful()) {
            throw new ConnectionException('provider_unavailable:'.$res->status());
        }

        return self::read($res, $this->account);
    }

    public function cancelOrder(string $externalId, string $idempotencyKey): string
    {
        $current = $this->getOrder($externalId);
        if ($current === null) {
            return 'not_found';
        }
        $atTerminal = $current['status'] === 'at_terminal';
        if (! in_array($current['status'], ['created', 'at_terminal'], true)) {
            return $current['status'];
        }
        $res = $this->client->cancelOrder($this->token(), $externalId, $idempotencyKey, $atTerminal);
        if ($res->status() === 202) {
            return 'at_terminal'; // cancelamento pedido no terminal: não é confirmação (vem pelo webhook/consulta)
        }
        if ($res->successful()) {
            return (string) ($res->json('status') ?? 'canceled');
        }

        return $this->getOrder($externalId)['status'] ?? 'not_found';
    }

    public function map(string $providerStatus): string
    {
        return match ($providerStatus) {
            'processed' => 'approved',
            'failed' => 'rejected',
            'canceled' => 'cancelled',
            'expired' => 'expired',
            'refunded' => 'refunded',
            default => 'pending', // created, at_terminal, action_required, processing
        };
    }

    /**
     * Situação conferida: só conta como "processed" se a ordem é desta conta e em BRL.
     *
     * @return array{status: string, amount_cents: int, reference: string|null, payment_id: string|null, method_type: string|null}
     */
    public static function read(Response $res, PaymentProviderAccount $account): array
    {
        $status = (string) $res->json('status');
        $user = $res->json('user_id');
        $currency = $res->json('currency');
        if (($user !== null && (string) $user !== $account->external_user_id) || ($currency !== null && $currency !== 'BRL')) {
            $status = 'mismatch';
        }
        $payment = (array) $res->json('transactions.payments.0', []);
        $amount = $payment['paid_amount'] ?? $payment['amount'] ?? $res->json('total_paid_amount') ?? $res->json('total_amount') ?? '0';

        return ['status' => $status, 'amount_cents' => self::cents((string) $amount), 'reference' => is_string($res->json('external_reference')) ? $res->json('external_reference') : null,
            'payment_id' => isset($payment['id']) ? (string) $payment['id'] : null,
            'method_type' => isset($payment['payment_method']['type']) ? (string) $payment['payment_method']['type'] : null];
    }

    public static function money(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** "80.00" / "80" / 80 → 8000, sem float. */
    public static function cents(string $v): int
    {
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', trim($v), $m)) {
            return -1;
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    private function token(): string
    {
        return $this->accounts->accessToken($this->account);
    }
}
