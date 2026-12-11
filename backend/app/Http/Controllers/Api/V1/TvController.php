<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Branding\SaveLogo;
use App\Actions\Displays\ManageDisplay;
use App\Domain\Display\DisplayBoard;
use App\Domain\Display\DisplayToken;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Display;
use App\Models\DisplayPromotion;
use App\Models\Organization;
use App\Models\Visit;
use App\Support\RealtimeAuth;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Lado da TV (sem login de pessoa): pareamento por código e token de aparelho (regras T3–T5).
 * O token só dá acesso ao estado do painel da própria tela.
 */
final class TvController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function pair(Request $request, ManageDisplay $manage): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']]);

        return response()->json(['data' => ['token' => $manage->pair($data['code'])]], 201);
    }

    public function state(Request $request): JsonResponse
    {
        $display = $this->display($request);
        $organization = $this->context->organization();

        return response()->json(['data' => DisplayBoard::build($display) + [
            'organization' => [
                'name' => $organization->publicName(),
                'palette' => $organization->branding()['palette'],
                'tv_theme' => $organization->effectiveTvTheme(), // 1.21 (T5)
                'has_logo' => $organization->logo_path !== null,
            ],
            'realtime' => RealtimeAuth::clientConfig() === null ? null
                : RealtimeAuth::clientConfig() + ['channel' => 'private-display.'.$display->unit_id],
        ]]);
    }

    public function logo(Request $request): Response
    {
        $this->display($request);
        $path = $this->context->organization()->logo_path;
        if ($path === null || ! Storage::disk(SaveLogo::DISK)->exists($path)) {
            throw new NotFoundHttpException;
        }

        return Storage::disk(SaveLogo::DISK)->response($path, 'logo.png', [
            'Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** PR5: só promoção que esta TV mostraria agora. */
    public function promotionImage(Request $request, string $promotion): Response
    {
        $display = $this->display($request);
        $promo = DisplayPromotion::query()->showingOn($display->unit, CarbonImmutable::now())->whereKey($promotion)->first()
            ?? throw new NotFoundHttpException;

        return DisplayPromotionController::serve($promo);
    }

    /** CF4: só a foto de quem foi chamado hoje nesta unidade e consentiu. */
    public function clientPhoto(Request $request, string $visit): Response
    {
        $display = $this->display($request);
        $dayStart = CarbonImmutable::now()->setTimezone($display->unit->timezone)->startOfDay();
        $model = Visit::query()->with(['client', 'appointment.client'])->where('unit_id', $display->unit_id)
            ->whereNotNull('called_at')->where('called_at', '>=', $dayStart)->whereKey($visit)->first();
        $client = $model?->photoClient() ?? throw new NotFoundHttpException;

        return ClientController::servePhoto($client);
    }

    public function realtimeAuth(Request $request): JsonResponse
    {
        $display = $this->display($request);
        $data = $request->validate(['socket_id' => ['required', 'string', 'max:40'], 'channel_name' => ['required', 'string', 'max:120']]);
        if (RealtimeAuth::unitFrom($data['channel_name'], 'display') !== $display->unit_id) {
            throw new BusinessRuleException('forbidden', 'Você não tem permissão para esta ação.', 403);
        }

        return response()->json(RealtimeAuth::sign($data['socket_id'], $data['channel_name']));
    }

    private function display(Request $request): Display
    {
        $token = (string) $request->bearerToken();
        /** @var Display|null $display */
        $display = $token === '' ? null : $this->context->withoutTenancy(fn () => Display::query()->with('unit')
            ->where('token_hash', DisplayToken::tokenHash($token))->where('status', 'active')->first());
        $organization = $display ? $this->context->withoutTenancy(fn () => Organization::query()->find($display->organization_id)) : null;
        if ($display === null || $organization === null || $organization->status !== 'active') {
            throw new BusinessRuleException('display_unpaired', 'Esta TV não está conectada. Gere um código no sistema.', 401);
        }
        $this->context->set($organization, null);
        if ($display->last_seen_at === null || $display->last_seen_at->lt(now()->subMinute())) {
            $display->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        return $display;
    }
}
