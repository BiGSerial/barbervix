<?php

namespace App\Support\Tenancy;

use App\Exceptions\BusinessRuleException;
use App\Models\Organization;
use App\Models\User;
use App\Support\Platform\PlatformAdmin;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * O endereço decide o lugar (1.37, H1–H7). O BarberVix é um SaaS:
 * - endereço da empresa (`tenancy.platform_host`): página do BarberVix e painel de clientes, só para a equipe BarberVix;
 * - endereço de cada barbearia (`<endereco>.<domínio>`): página e painel dela, e só dela.
 * O endereço identifica o lugar; quem autoriza continua sendo o vínculo de cada pessoa.
 */
final class HostScope
{
    public const PLATFORM = 'platform';

    public const TENANT = 'tenant';

    public const UNKNOWN = 'unknown';

    /** Regra ligada? Desligada, tudo responde em qualquer endereço (só nos testes antigos de API). */
    public static function enforced(): bool
    {
        return (bool) config('tenancy.hosts');
    }

    public static function host(): string
    {
        return strtolower(explode(':', (string) request()->getHost())[0]);
    }

    public static function isPlatform(): bool
    {
        return self::host() === strtolower(explode(':', (string) config('tenancy.platform_host'))[0]);
    }

    public static function kind(): string
    {
        if (self::isPlatform()) {
            return self::PLATFORM;
        }

        return self::organization() !== null ? self::TENANT : self::UNKNOWN;
    }

    /** A barbearia do endereço (ativa ou não; quem chama decide). */
    public static function organization(): ?Organization
    {
        if (self::isPlatform()) {
            return null;
        }
        $request = request();
        if (! $request->attributes->has('host_organization')) {
            $request->attributes->set('host_organization', Subdomain::resolve($request->getHost()) ?? false);
        }
        $org = $request->attributes->get('host_organization');

        return $org instanceof Organization ? $org : null;
    }

    /** H3: rota de uma barbearia só no endereço dela. */
    public static function allowsOrganization(Organization $organization): bool
    {
        return ! self::enforced() || self::organization()?->id === $organization->id;
    }

    /** H4: painel de clientes só no endereço do BarberVix. */
    public static function allowsPlatform(): bool
    {
        return ! self::enforced() || self::isPlatform();
    }

    /** Rotas públicas de barbearia (TV, chegada, convite, link de pagamento): só num endereço de barbearia. */
    public static function requireTenant(): ?Organization
    {
        if (! self::enforced()) {
            return self::organization();
        }

        return self::organization() ?? throw new NotFoundHttpException;
    }

    /**
     * H2: no endereço do BarberVix só entra a equipe BarberVix. Conferido depois da senha, então
     * quem não sabe a senha não descobre nada. Endereço desconhecido: nada entra.
     */
    public static function assertCanSignIn(User $user): void
    {
        if (! self::enforced()) {
            return;
        }
        if (self::isPlatform()) {
            if (! PlatformAdmin::is($user)) {
                throw new BusinessRuleException('wrong_address', 'Esta entrada é da equipe BarberVix. Entre pelo endereço da sua barbearia.', 403);
            }

            return;
        }
        if (self::organization() === null) {
            throw new NotFoundHttpException;
        }
    }
}
