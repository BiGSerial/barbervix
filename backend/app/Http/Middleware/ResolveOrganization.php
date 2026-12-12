<?php

namespace App\Http\Middleware;

use App\Domain\Billing\BillingStatus;
use App\Domain\Usage\UsageMeter;
use App\Exceptions\BusinessRuleException;
use App\Models\Membership;
use App\Models\Organization;
use App\Support\Tenancy\HostScope;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenancyIndex;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Define o contexto de organização a partir de /organizations/{organization}/...
 *
 * Organização inexistente, inativa ou sem vínculo ativo do usuário responde 404
 * (não 403), para não revelar a existência de organizações de terceiros.
 *
 * Com banco por barbearia (ADR-0008): confere o índice central antes de abrir o banco dela e,
 * já dentro, confere o vínculo de novo (o índice só evita abrir bancos à toa; quem vale é o vínculo).
 */
final class ResolveOrganization
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $organizationId = (string) $request->route('organization');
        $user = $request->user();

        $organization = $user && preg_match('/^[0-9a-f\-]{36}$/i', $organizationId)
            ? Organization::query()->find($organizationId)
            : null;

        if (! $organization || ! $organization->isActive() || ! Tenancy::available($organization)
            || ! HostScope::allowsOrganization($organization) // H3: só no endereço dela
            || ! TenancyIndex::hasActiveMembership($organization->id, (string) $user->getAuthIdentifier())) {
            throw new NotFoundHttpException;
        }

        Tenancy::enter($organization);
        try {
            $membership = Membership::query()
                ->withoutGlobalScope('organization')
                ->with(['role', 'units'])
                ->where('organization_id', $organization->id)
                ->where('user_id', $user->getAuthIdentifier())
                ->where('status', Membership::STATUS_ACTIVE)
                ->first();

            if (! $membership) {
                throw new NotFoundHttpException;
            }

            // 1.38 (U2): consumo da barbearia, só contagem.
            UsageMeter::hit($organization->id, 'api_requests');
            $request->attributes->set('metered_organization_id', $organization->id); // 1.40 (M5)
            UsageMeter::activeUser($organization->id, (string) $user->getAuthIdentifier());
            // 1.38 (S1): mensalidade muito atrasada => só consulta (offline continua sincronizando).
            if (! $request->isMethodSafe() && ! $request->routeIs('offline.sync') && BillingStatus::of($organization)->readOnly()) {
                throw new BusinessRuleException('billing_read_only', 'Esta barbearia está só para consulta por mensalidade em aberto. Fale com a BarberVix.', 423);
            }

            $this->context->set($organization, $membership);
            // O parâmetro já foi consumido aqui; controllers recebem o contexto, não o ID cru.
            $request->route()?->forgetParameter('organization');

            try {
                return $next($request);
            } finally {
                $this->context->clear();
            }
        } finally {
            Tenancy::leave();
        }
    }
}
