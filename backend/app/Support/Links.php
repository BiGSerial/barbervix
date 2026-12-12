<?php

namespace App\Support;

use App\Models\Organization;
use App\Support\Tenancy\HostScope;

/**
 * Endereços que vão nos e-mails (1.37).
 *
 * Com a regra de endereços ligada (produção, H1–H7), cada barbearia só funciona no endereço dela
 * (<endereco>.<domínio>) e a BarberVix no endereço da plataforma: os links usam sempre esses
 * endereços, nunca o FRONTEND_URL (que pode apontar para um endereço antigo ou de apresentação).
 * Sem a regra (desenvolvimento num endereço só), vale o FRONTEND_URL.
 */
final class Links
{
    public static function app(string $path): string
    {
        if (HostScope::enforced()) {
            return self::origin((string) config('tenancy.platform_host')).'/'.ltrim($path, '/');
        }

        return rtrim((string) config('app.frontend_url'), '/').'/'.ltrim($path, '/');
    }

    public static function site(?Organization $organization, string $path): string
    {
        if ($organization === null || $organization->subdomain === null) {
            return self::app($path);
        }
        $domain = strtolower((string) config('tenancy.domain'));
        if (! HostScope::enforced() && ! self::frontendUnder($domain)) {
            return self::app($path); // um endereço só: o web não está no domínio das barbearias
        }

        return self::origin($organization->subdomain.'.'.$domain).'/'.ltrim($path, '/');
    }

    /**
     * Esquema e porta do FRONTEND_URL só quando ele está no mesmo domínio (desenvolvimento, por
     * exemplo localhost:8088); fora disso, https sem porta.
     */
    private static function origin(string $host): string
    {
        $parts = parse_url((string) config('app.frontend_url'));
        $domain = strtolower((string) config('tenancy.domain'));
        if (self::frontendUnder($domain) || strtolower((string) ($parts['host'] ?? '')) === strtolower((string) config('tenancy.platform_host'))) {
            return ($parts['scheme'] ?? 'https').'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
        }

        return 'https://'.$host;
    }

    private static function frontendUnder(string $domain): bool
    {
        $host = strtolower((string) (parse_url((string) config('app.frontend_url'), PHP_URL_HOST) ?? ''));

        return $host !== '' && $domain !== '' && ($host === $domain || str_ends_with($host, '.'.$domain));
    }
}
