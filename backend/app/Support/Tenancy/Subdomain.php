<?php

namespace App\Support\Tenancy;

use App\Models\Organization;

/** Endereço <endereco>.<domínio> da barbearia (ADR-0008). Só identifica: nunca autoriza. */
final class Subdomain
{
    public const PATTERN = '/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/';

    public static function normalize(string $value): string
    {
        return strtolower(trim($value));
    }

    /** Motivo de recusa, ou null se o endereço pode ser usado. */
    public static function problem(string $value, ?Organization $except = null): ?string
    {
        $value = self::normalize($value);
        if (! preg_match(self::PATTERN, $value) || str_contains($value, '--')) {
            return 'Use de 3 a 40 letras minúsculas, números e hífen (sem começar ou terminar com hífen).';
        }
        if (in_array($value, (array) config('tenancy.reserved'), true)) {
            return 'Este endereço é reservado.';
        }
        $taken = Organization::query()->where('subdomain', $value)->when($except, fn ($q) => $q->whereKeyNot($except?->id))->exists()
            || Tenancy::centralDb()->table('reserved_subdomains')->where('subdomain', $value)->where('until', '>', now())
                ->when($except, fn ($q) => $q->where('organization_id', '!=', $except?->id))->exists();

        return $taken ? 'Este endereço já está em uso.' : null;
    }

    /** A barbearia do endereço do host, ou null (domínio errado, desconhecido ou encerrado). */
    public static function resolve(string $host): ?Organization
    {
        $domain = '.'.strtolower((string) config('tenancy.domain'));
        $host = strtolower(explode(':', $host)[0]);
        if (! str_ends_with($host, $domain)) {
            return null;
        }
        $label = substr($host, 0, -strlen($domain));
        if (! preg_match(self::PATTERN, $label)) {
            return null;
        }
        $org = Organization::query()->where('subdomain', $label)->whereNotIn('db_status', ['closed'])->first();
        if ($org === null) {
            $moved = Tenancy::centralDb()->table('reserved_subdomains')->where('subdomain', $label)->where('until', '>', now())->value('organization_id');
            $org = $moved === null ? null : Organization::query()->whereKey((string) $moved)->first();
        }

        return $org;
    }
}
