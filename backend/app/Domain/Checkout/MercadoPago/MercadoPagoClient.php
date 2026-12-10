<?php

namespace App\Domain\Checkout\MercadoPago;

use App\Exceptions\BusinessRuleException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente HTTP das APIs do Mercado Pago usadas pelo BarberVix (OAuth, Orders, terminais, lojas e
 * caixas). Contratos conferidos na documentação oficial em 10/12/2026 (ver docs/etapa-1/1.33b).
 * Só host oficial, TLS verificado, sem redirecionamento, tempo-limite curto. Token nunca em log.
 * Nenhuma chamada de reembolso, transferência, split ou taxa existe aqui, de propósito.
 */
final class MercadoPagoClient
{
    /**
     * @param  array<string, string>  $body
     * @return array<string, mixed>
     */
    public function token(array $body): array
    {
        $r = $this->http(null)->asJson()->post($this->url('/oauth/token'), $body + [
            'client_id' => (string) config('checkout.mercadopago.client_id'), 'client_secret' => (string) config('checkout.mercadopago.client_secret'),
        ]);
        if (! $r->successful() || ! is_string($r->json('access_token'))) {
            throw new BusinessRuleException('provider_oauth_failed', 'O Mercado Pago recusou a autorização ('.self::code($r).').', 409);
        }

        return (array) $r->json();
    }

    /** @param  array<string, mixed>  $body */
    public function createOrder(string $token, string $idempotencyKey, array $body): Response
    {
        return $this->http($token)->asJson()->withHeaders(['X-Idempotency-Key' => $idempotencyKey])->post($this->url('/v1/orders'), $body);
    }

    public function getOrder(string $token, string $orderId): Response
    {
        return $this->http($token)->get($this->url('/v1/orders/'.self::id($orderId)));
    }

    public function cancelOrder(string $token, string $orderId, string $idempotencyKey, bool $atTerminal): Response
    {
        $headers = ['X-Idempotency-Key' => $idempotencyKey] + ($atTerminal ? ['x-allow-cancelable-status' => 'at_terminal'] : []);

        return $this->http($token)->withHeaders($headers)->post($this->url('/v1/orders/'.self::id($orderId).'/cancel'));
    }

    public function listTerminals(string $token, int $offset = 0): Response
    {
        return $this->http($token)->get($this->url('/terminals/v1/list'), ['limit' => 50, 'offset' => $offset]);
    }

    public function setupTerminal(string $token, string $terminalId, string $mode): Response
    {
        return $this->http($token)->asJson()->patch($this->url('/terminals/v1/setup'), ['terminals' => [['id' => $terminalId, 'operating_mode' => $mode]]]);
    }

    /** @param  array<string, mixed>  $body */
    public function createStore(string $token, string $userId, array $body): Response
    {
        return $this->http($token)->asJson()->post($this->url('/users/'.self::id($userId).'/stores'), $body);
    }

    /** @param  array<string, mixed>  $body */
    public function createPos(string $token, string $idempotencyKey, array $body): Response
    {
        return $this->http($token)->asJson()->withHeaders(['X-Idempotency-Key' => $idempotencyKey])->post($this->url('/v2/pos'), $body);
    }

    public static function code(Response $r): string
    {
        $j = $r->json();
        $code = is_array($j) ? ($j['errors'][0]['code'] ?? $j['error'] ?? $j['code'] ?? $j['message'] ?? null) : null;

        return mb_substr(is_string($code) ? $code : 'http_'.$r->status(), 0, 60);
    }

    private function http(?string $token): PendingRequest
    {
        $req = Http::withOptions(['allow_redirects' => false, 'verify' => true, 'connect_timeout' => (int) config('checkout.mercadopago.connect_timeout', 5)])
            ->timeout((int) config('checkout.mercadopago.timeout', 15))->acceptJson()->withUserAgent('BarberVix/1.33');

        return $token === null ? $req : $req->withToken($token);
    }

    private function url(string $path): string
    {
        $base = (string) config('checkout.mercadopago.api_url');
        $host = parse_url($base, PHP_URL_HOST);
        if (! str_starts_with($base, 'https://') || ! in_array($host, (array) config('checkout.mercadopago.allowed_hosts'), true)) {
            throw new BusinessRuleException('provider_unavailable', 'Endereço da operadora fora da lista oficial.', 503);
        }

        return rtrim($base, '/').$path;
    }

    /** Identificadores externos só com caracteres seguros no caminho. */
    private static function id(string $v): string
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,80}$/', $v)) {
            throw new BusinessRuleException('provider_unavailable', 'Identificador inválido.', 422);
        }

        return $v;
    }
}
