<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Branding\SaveLogo;
use App\Actions\Sites\ClientArea;
use App\Actions\Sites\ClientSiteSignup;
use App\Actions\Sites\PublicSite;
use App\Domain\Usage\UsageMeter;
use App\Http\Controllers\Controller;
use App\Models\ClientSession;
use App\Support\Tenancy\HostScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Página pública da barbearia, cadastro do cliente e entrada na área dele (1.37). */
final class PublicSiteController extends Controller
{
    public function __construct(private readonly PublicSite $site) {}

    /** Qual página este endereço mostra: a da barbearia (pelo endereço) ou a do BarberVix. */
    public function host(Request $request): JsonResponse
    {
        $org = HostScope::organization();
        $kind = HostScope::enforced() ? HostScope::kind() : ($org !== null ? HostScope::TENANT : HostScope::PLATFORM);

        return response()->json(['data' => [
            // platform: página do BarberVix e entrada da equipe BarberVix; tenant: página e painel da barbearia
            'kind' => $kind,
            'subdomain' => $org?->subdomain,
            'name' => $org?->publicName(),
            'site_enabled' => $org !== null && $org->site_enabled,
            'contact_email' => $kind === HostScope::PLATFORM ? (config('tenancy.contact_email') ?: null) : null,
        ]]);
    }

    public function show(string $subdomain): JsonResponse
    {
        $org = $this->site->find($subdomain);
        UsageMeter::hit($org->id, 'site_views'); // 1.38 (U2)

        return response()->json(['data' => $this->site->show($org)]);
    }

    public function logo(string $subdomain): Response
    {
        $org = $this->site->find($subdomain);
        if ($org->logo_path === null || ! Storage::disk(SaveLogo::DISK)->exists($org->logo_path)) {
            throw new NotFoundHttpException;
        }

        return Storage::disk(SaveLogo::DISK)->response($org->logo_path, 'logo.png', [
            'Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=86400', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * App instalável da área do cliente (1.37, M8): nome e cor da barbearia; abre direto na área.
     * Os ícones são os do BarberVix (o logo da barbearia pode ter qualquer tamanho) mais o logo.
     */
    public function manifest(Request $request, string $subdomain): JsonResponse
    {
        $org = $this->site->find($subdomain);
        $branding = $org->branding();
        $byPath = $request->boolean('caminho');
        $start = $byPath ? '/minha-area?b='.$org->subdomain : '/minha-area';
        $icons = [
            ['src' => '/icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
            ['src' => '/icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png'],
        ];
        if ($org->logo_path !== null) {
            array_unshift($icons, ['src' => "/api/v1/public/sites/{$org->subdomain}/logo?v=".$org->logo_updated_at?->getTimestamp(), 'sizes' => 'any', 'type' => 'image/png']);
        }

        return response()->json([
            'id' => $start, 'name' => $branding['display_name'], 'short_name' => mb_substr($branding['display_name'], 0, 12),
            'description' => 'Seus horários na '.$branding['display_name'].'.', 'lang' => 'pt-BR',
            'start_url' => $start, 'scope' => '/', 'display' => 'standalone',
            'background_color' => $branding['palette']['base'], 'theme_color' => $branding['palette']['base'], 'icons' => $icons,
        ], 200, ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'public, max-age=3600']);
    }

    public function signup(Request $request, string $subdomain, ClientSiteSignup $signup): JsonResponse
    {
        $org = $this->site->find($subdomain);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'phone' => ['nullable', 'string', 'max:30'],
            'consent' => ['accepted'],
        ], ['consent.accepted' => 'Para se cadastrar, aceite o uso dos seus dados descrito abaixo.']);
        $signup->request($org, $data['name'], $data['email'], $data['phone'] ?? null);

        return response()->json(['data' => ['message' => 'Enviamos um link para o seu e-mail. Abra para concluir o cadastro.']], 202);
    }

    public function confirmSignup(Request $request, ClientSiteSignup $signup, ClientArea $area): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:100']]);
        $result = $signup->confirm($data['token']);
        $token = $area->open($result['organization'], $result['client_id']);

        return response()->json(['data' => [
            'first_name' => $result['first_name'], 'existing' => $result['existing'],
            'organization' => ['name' => $result['organization']->publicName(), 'subdomain' => $result['organization']->subdomain],
        ]])->withCookie($this->cookie($request, $token));
    }

    public function requestLogin(Request $request, string $subdomain, ClientArea $area): JsonResponse
    {
        $org = $this->site->find($subdomain);
        $data = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:254']]);
        $area->requestLogin($org, $data['email']);

        return response()->json(['data' => ['message' => 'Se este e-mail tiver cadastro aqui, enviamos um link para entrar.']], 202);
    }

    public function openSession(Request $request, ClientArea $area): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:100']]);
        $result = $area->openFromLogin($data['token']);

        return response()->json(['data' => ['organization' => ['subdomain' => $result['organization']->subdomain]]])
            ->withCookie($this->cookie($request, $result['token']));
    }

    private function cookie(Request $request, string $token): Cookie
    {
        return cookie(ClientSession::COOKIE, $token, ClientSession::DAYS * 24 * 60, '/api/v1/client', null, $request->isSecure(), true, false, 'strict');
    }
}
