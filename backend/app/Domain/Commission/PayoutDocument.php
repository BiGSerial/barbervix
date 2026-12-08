<?php

namespace App\Domain\Commission;

use App\Models\CommissionPayout;
use App\Support\Money;

/**
 * Conteúdo congelado do recibo e a impressão digital dele (1.14, R6 e R11).
 * O hash usa JSON canônico (chaves em ordem), porque o banco (jsonb) não guarda a ordem original.
 */
final class PayoutDocument
{
    public const VERSION = 2; // 2: serviços e consumo discriminados (1.15)

    public const LEGAL = 'Assinatura eletrônica simples, aceita entre as partes (MP 2.200-2/2001, art. 10, § 2º). '
        .'Não é assinatura com certificado ICP-Brasil. Este recibo comprova o pagamento da comissão informada e '
        .'não substitui folha de pagamento, holerite ou contrato de parceria.';

    public static function declaration(int $netCents): string
    {
        return 'Declaro que recebi '.Money::format($netCents).' referente a este acerto de comissão e aceito assiná-lo eletronicamente.';
    }

    /** @param  array<string, mixed>  $document */
    public static function hash(array $document): string
    {
        return hash('sha256', self::canonical($document));
    }

    public static function intact(CommissionPayout $payout): bool
    {
        return hash_equals($payout->document_hash, self::hash($payout->document));
    }

    /** @param  array<mixed>  $value */
    public static function canonical(array $value): string
    {
        return (string) json_encode(self::sort($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private static function sort(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn ($v) => is_array($v) ? self::sort($v) : $v, $value);
    }
}
