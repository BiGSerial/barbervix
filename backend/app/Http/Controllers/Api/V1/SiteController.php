<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Tenancy\Subdomain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Qual barbearia este endereço mostra (ADR-0008): só a marca pública, para a tela de entrada. Não
 * autoriza nada; o acesso continua exigindo vínculo. Endereço desconhecido: resposta genérica.
 */
final class SiteController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $org = Subdomain::resolve($request->getHost());
        if ($org === null || in_array($org->db_status, ['provisioning', 'failed'], true)) {
            return response()->json(['data' => ['found' => false]]);
        }
        $available = $org->isActive() && ! in_array($org->db_status, ['suspended', 'closing'], true);
        $branding = $org->branding();

        return response()->json(['data' => [
            'found' => true, 'available' => $available,
            'organization' => ['id' => $org->id, 'name' => $branding['display_name'], 'palette' => $branding['palette'], 'logo_url' => $available ? $branding['logo_url'] : null],
            // Endereço antigo: o web troca para o novo (redireciona por 90 dias).
            'canonical_host' => $org->subdomain === null ? null : $org->subdomain.'.'.config('tenancy.domain'),
        ]]);
    }
}
