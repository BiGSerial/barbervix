<?php

namespace App\Actions\Branding;

use App\Audit\AuditLogger;
use App\Domain\Branding\BrandPalette;
use App\Domain\Organizations\Features;
use App\Exceptions\BusinessRuleException;
use App\Models\Organization;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Facades\DB;

/** Altera nome de exibição e cor da marca da organização do contexto. */
final class UpdateBranding
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  array{display_name?: string|null, brand_color?: string, theme?: string, tv_theme?: string}  $data */
    public function __invoke(Organization $organization, array $data): Organization
    {
        return Tenancy::centralDb()->transaction(fn () => DB::transaction(function () use ($organization, $data) {
            $org = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $before = $org->getAttributes();

            if (array_key_exists('display_name', $data)) {
                $name = trim((string) $data['display_name']);
                $org->display_name = $name === '' ? null : $name;
            }
            if (isset($data['theme']) || isset($data['tv_theme'])) {
                if (! Features::enabled($org, Features::CUSTOMIZATION)) { // T6
                    throw new BusinessRuleException('feature_unavailable', 'Temas não estão disponíveis para esta barbearia.', 403);
                }
                $org->theme = $data['theme'] ?? $org->theme;
                $org->tv_theme = $data['tv_theme'] ?? $org->tv_theme;
            }
            foreach (['site_enabled', 'site_show_prices', 'site_client_signup'] as $key) { // 1.37: página pública
                if (array_key_exists($key, $data)) {
                    $org->{$key} = (bool) $data[$key];
                }
            }
            if (isset($data['brand_color'])) {
                $org->brand_color = BrandPalette::normalize($data['brand_color']);
            }

            $org->save();
            [$old, $new] = AuditLogger::diff($before, $org);
            if ($new !== []) {
                $this->audit->record('organization.branding_updated', $org, $old, $new);
            }

            return $org;
        }));
    }
}
