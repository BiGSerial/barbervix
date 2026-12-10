<?php

namespace App\Domain\Checkout;

/**
 * Provedor externo de cobrança (1.33). O estabelecimento tem conta própria na operadora; o BarberVix só
 * pede a cobrança e consulta o resultado. Sem split, sem taxa por venda, sem repasse, sem dados de cartão.
 */
interface CheckoutProvider
{
    public function key(): string;

    public function environment(): string;

    /** @return list<string> canais suportados (point, qr, pix) */
    public function channels(): array;

    /** Canal que exige maquininha reservada. */
    public function usesTerminal(string $channel): bool;

    /**
     * Cria a ordem. Repetir com a mesma chave de idempotência devolve a mesma ordem.
     *
     * @return array{external_id: string, status: string, qr_data?: string|null}
     */
    public function createOrder(OrderRequest $request): array;

    /**
     * Situação autoritativa, consultada pelo backend.
     *
     * @return array{status: string, amount_cents: int, reference?: string|null, payment_id?: string|null, method_type?: string|null}|null null = não encontrada
     */
    public function getOrder(string $externalId): ?array;

    /** Cancela ordem ainda não paga; devolve a situação após o pedido. */
    public function cancelOrder(string $externalId, string $idempotencyKey): string;

    /** Mapeia a situação do provedor: pending, approved, rejected, cancelled, expired, refunded. */
    public function map(string $providerStatus): string;
}
