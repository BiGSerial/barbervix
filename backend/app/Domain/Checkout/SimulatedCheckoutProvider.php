<?php

namespace App\Domain\Checkout;

use App\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * SIMULADOR de operadora (1.33a). Não fala com nenhuma operadora, não gera Pix nem cobrança real e
 * não move dinheiro. Recusado em produção. Serve para exercitar estados, idempotência e a baixa da
 * comanda pelo backend antes de existir integração homologada.
 */
final class SimulatedCheckoutProvider implements CheckoutProvider
{
    public static function enabled(): bool
    {
        return (bool) config('checkout.simulator') && ! app()->isProduction();
    }

    public function key(): string
    {
        return 'simulator';
    }

    public function environment(): string
    {
        return 'simulation';
    }

    public function channels(): array
    {
        return ['point', 'pix'];
    }

    public function usesTerminal(string $channel): bool
    {
        return false;
    }

    public function createOrder(OrderRequest $request): array
    {
        $this->guard();
        $idempotencyKey = $request->idempotencyKey;
        $amountCents = $request->amountCents;
        $existing = DB::table('checkout_simulated_orders')->where('idempotency_key', $idempotencyKey)->first();
        if ($existing !== null) {
            return ['external_id' => (string) $existing->external_id, 'status' => (string) $existing->status];
        }
        $external = 'SIM-'.substr(str_shuffle(str_repeat('ABCDEFGHJKLMNPQRSTUVWXYZ', 3)), 0, 12); // só letras: cabe na referência do caixa
        DB::table('checkout_simulated_orders')->insert(['id' => (string) Str::uuid7(), 'external_id' => $external, 'idempotency_key' => $idempotencyKey,
            'amount_cents' => $amountCents, 'status' => 'at_terminal', 'created_at' => now(), 'updated_at' => now()]);

        return ['external_id' => $external, 'status' => 'at_terminal'];
    }

    public function getOrder(string $externalId): ?array
    {
        $this->guard();
        $o = DB::table('checkout_simulated_orders')->where('external_id', $externalId)->first();

        return $o === null ? null : ['status' => (string) $o->status, 'amount_cents' => (int) $o->amount_cents];
    }

    public function cancelOrder(string $externalId, string $idempotencyKey): string
    {
        $this->guard();
        DB::table('checkout_simulated_orders')->where('external_id', $externalId)->where('status', 'at_terminal')->update(['status' => 'canceled', 'updated_at' => now()]);

        return (string) DB::table('checkout_simulated_orders')->where('external_id', $externalId)->value('status');
    }

    /** Evento do simulador: o "cliente" paga ou recusa no terminal simulado. */
    public function simulate(string $externalId, string $outcome): void
    {
        $this->guard();
        DB::table('checkout_simulated_orders')->where('external_id', $externalId)->where('status', 'at_terminal')
            ->update(['status' => $outcome === 'approve' ? 'processed' : 'failed', 'updated_at' => now()]);
    }

    public function map(string $providerStatus): string
    {
        return match ($providerStatus) {
            'processed' => 'approved', 'failed' => 'rejected', 'canceled' => 'cancelled', 'expired' => 'expired', default => 'pending',
        };
    }

    private function guard(): void
    {
        if (! self::enabled()) {
            throw new BusinessRuleException('checkout_unavailable', 'Cobrança externa indisponível: nenhuma operadora homologada.', 503);
        }
    }
}
