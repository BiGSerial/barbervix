<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\HostScope;
use App\Support\Tenancy\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Rotas públicas que não levam a barbearia na URL (TV, check-in, convite): com banco por barbearia,
 * o endereço diz em qual banco procurar o token (ADR-0008). Endereço desconhecido: 404 genérico.
 * O token continua sendo a credencial; o endereço só identifica.
 */
final class ResolveSiteOrganization
{
    public function handle(Request $request, Closure $next): Response
    {
        $organization = HostScope::requireTenant(); // H5: só num endereço de barbearia
        if (! Tenancy::enabled()) {
            return $next($request);
        }
        if ($organization === null || ! $organization->isActive() || ! Tenancy::available($organization)) {
            throw new NotFoundHttpException;
        }

        return Tenancy::run($organization, fn () => $next($request));
    }
}
