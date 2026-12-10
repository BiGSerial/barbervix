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

    /** @return list<string> canais suportados (point, pix) */
    public function channels(): array;

    /** @return array{external_id: string, status: string} */
    public function createOrder(string $idempotencyKey, int $amountCents, string $channel, string $reference): array;

    /**
     * Situação autoritativa, consultada pelo backend.
     *
     * @return array{status: string, amount_cents: int}|null null = não encontrada
     */
    public function getOrder(string $externalId): ?array;

    /** Cancela ordem ainda não paga; devolve a situação após o pedido. */
    public function cancelOrder(string $externalId): string;

    /** Mapeia a situação do provedor para a nossa: pending, approved, rejected, cancelled, expired. */
    public function map(string $providerStatus): string;
}
