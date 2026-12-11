<?php

namespace App\Support;

use App\Models\Organization;

/**
 * Endereços que vão nos e-mails (1.37). O da barbearia usa o endereço dela (<endereco>.<domínio>)
 * quando o web está no mesmo domínio; senão, o endereço geral do web.
 */
final class Links
{
    public static function app(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/'.ltrim($path, '/');
    }

    public static function site(?Organization $organization, string $path): string
    {
        $base = (string) config('app.frontend_url');
        $parts = parse_url($base);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $domain = strtolower((string) config('tenancy.domain'));
        if ($organization === null || $organization->subdomain === null || $host === '' || ($host !== $domain && ! str_ends_with($host, '.'.$domain))) {
            return self::app($path);
        }
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return ($parts['scheme'] ?? 'https').'://'.$organization->subdomain.'.'.$domain.$port.'/'.ltrim($path, '/');
    }
}
