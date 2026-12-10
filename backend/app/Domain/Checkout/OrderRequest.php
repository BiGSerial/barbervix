<?php

namespace App\Domain\Checkout;

/** Pedido de cobrança montado pelo servidor (valor sempre calculado aqui). */
final class OrderRequest
{
    public function __construct(
        public readonly string $idempotencyKey,
        public readonly string $reference,      // external_reference: id da tentativa, sem dado pessoal
        public readonly int $amountCents,
        public readonly string $channel,        // point | qr | pix
        public readonly string $description,
        public readonly int $expiresInSeconds,
        public readonly ?string $terminalId = null,
        public readonly ?string $externalPosId = null,
        public readonly ?string $payerEmail = null, // Pix online: exigido pela operadora; repassado, não guardado
    ) {}
}
