<?php

namespace App\Domain\Organizations;

use App\Models\Organization;

/**
 * Chaves de recurso por barbearia (1.21, T6). Preparadas para planos futuros; hoje sem cobrança, os
 * padrões valem para todas. Quem altera é o painel Vixforge (etapa SaaS); a interface só lê.
 */
final class Features
{
    public const CUSTOMIZATION = 'customization';

    public const DEFAULTS = [self::CUSTOMIZATION => true];

    public static function enabled(Organization $org, string $feature): bool
    {
        return (bool) (($org->features ?? [])[$feature] ?? self::DEFAULTS[$feature] ?? false);
    }
}
