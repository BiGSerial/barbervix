<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Branding\SaveLogo;
use App\Actions\Branding\UpdateBranding;
use App\Domain\Access\Permission;
use App\Domain\Branding\BrandPalette;
use App\Domain\Branding\ThemePresets;
use App\Domain\Organizations\Features;
use App\Http\Controllers\Controller;
use App\Http\Requests\BrandingRequest;
use App\Http\Requests\LogoRequest;
use App\Support\Links;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class BrandingController extends Controller
{
    public function show(TenantContext $context): JsonResponse
    {
        return $this->respond($context);
    }

    public function update(BrandingRequest $request, UpdateBranding $update, TenantContext $context): JsonResponse
    {
        /** @var array{display_name?: string|null, brand_color?: string, theme?: string, tv_theme?: string, site_enabled?: bool, site_show_prices?: bool, site_client_signup?: bool} $data */
        $data = $request->validated();
        $update($context->organization(), $data);

        return $this->respond($context, fresh: true);
    }

    /** Prévia da paleta para uma cor, sem salvar (a interface não calcula cores). */
    public function preview(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::OrganizationManage);
        $data = $request->validate(['brand_color' => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'], 'theme' => ['sometimes', Rule::in(ThemePresets::keys())]]);

        return response()->json(['data' => ['palette' => BrandPalette::from($data['brand_color'], $data['theme'] ?? ThemePresets::DEFAULT)]]);
    }

    public function storeLogo(LogoRequest $request, SaveLogo $save, TenantContext $context): JsonResponse
    {
        /** @var UploadedFile $file */
        $file = $request->file('logo');
        $save->store($context->organization(), $file);

        return $this->respond($context, fresh: true);
    }

    public function destroyLogo(SaveLogo $save, TenantContext $context): JsonResponse
    {
        $this->authorizePermission(Permission::OrganizationManage);
        $save->remove($context->organization());

        return $this->respond($context, fresh: true);
    }

    public function logo(TenantContext $context): Response
    {
        $path = $context->organization()->logo_path;
        if ($path === null || ! Storage::disk(SaveLogo::DISK)->exists($path)) {
            throw new NotFoundHttpException;
        }

        return Storage::disk(SaveLogo::DISK)->response($path, 'logo.png', [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function respond(TenantContext $context, bool $fresh = false): JsonResponse
    {
        $org = $context->organization();
        if ($fresh) {
            $org->refresh();
        }

        return response()->json(['data' => $org->branding() + [
            'default_color' => BrandPalette::DEFAULT_COLOR,
            'legal_name' => $org->name,
            // 1.21: temas disponíveis e se a personalização está ligada (T6).
            'saved_theme' => $org->theme, 'saved_tv_theme' => $org->tv_theme,
            'customization' => Features::enabled($org, Features::CUSTOMIZATION),
            'theme_options' => ThemePresets::options(),
            // 1.37: página pública da barbearia
            'site' => [
                'enabled' => $org->site_enabled, 'show_prices' => $org->site_show_prices, 'client_signup' => $org->site_client_signup,
                'subdomain' => $org->subdomain, 'url' => $org->subdomain === null ? null : Links::site($org, '/'),
                'path' => $org->subdomain === null ? null : '/b/'.$org->subdomain,
            ],
            'allowed_actions' => $context->can(Permission::OrganizationManage) ? ['update'] : [],
        ]]);
    }
}
