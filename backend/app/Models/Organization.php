<?php

namespace App\Models;

use App\Domain\Branding\BrandPalette;
use App\Domain\Branding\ThemePresets;
use App\Domain\Organizations\Features;
use App\Models\Concerns\OnCentralConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property string $status
 * @property string|null $display_name
 * @property string $brand_color
 * @property string|null $logo_path
 * @property Carbon|null $logo_updated_at
 * @property array<string, mixed>|null $pricing regras de preço (1.20)
 * @property string $theme tema de fundo (1.21)
 * @property string $tv_theme dark|light
 * @property bool $site_enabled página pública da barbearia (1.37)
 * @property bool $site_show_prices
 * @property bool $site_client_signup
 * @property array<string, bool>|null $features chaves de recurso (1.21)
 * @property string|null $subdomain endereço <subdomain>.barbervix.com.br (ADR-0008)
 * @property string $db_status shared|provisioning|ready|failed|suspended|closing|closed
 * @property string|null $database_name
 * @property Carbon|null $provisioned_at
 * @property string|null $provision_error
 * @property int|null $unit_limit limite de unidades (S3); null = sem limite
 * @property string|null $suspension_reason
 * @property Carbon|null $suspended_at
 * @property string|null $provision_owner_id
 * @property bool $demo barbearia de demonstração (S4), só no cadastro
 * @property Carbon|null $demo_restored_at
 * @property Carbon|null $deletion_scheduled_for exclusão definitiva agendada (1.39)
 * @property string|null $deletion_requested_by
 * @property Carbon|null $closed_at dados apagados em (1.39)
 */
class Organization extends Model
{
    use HasUuids;
    use OnCentralConnection;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    protected $fillable = ['name', 'slug', 'status'];

    protected $attributes = [
        'brand_color' => BrandPalette::DEFAULT_COLOR,
        'theme' => ThemePresets::DEFAULT,
        'tv_theme' => 'dark',
        'db_status' => 'shared',
        'site_enabled' => true, // 1.37
        'site_show_prices' => true,
        'site_client_signup' => true,
    ];

    protected function casts(): array
    {
        return ['logo_updated_at' => 'datetime', 'pricing' => 'array', 'features' => 'array', 'provisioned_at' => 'datetime', 'suspended_at' => 'datetime', 'demo' => 'boolean', 'demo_restored_at' => 'datetime', 'deletion_scheduled_for' => 'datetime', 'closed_at' => 'datetime', 'unit_limit' => 'integer', 'site_enabled' => 'boolean', 'site_show_prices' => 'boolean', 'site_client_signup' => 'boolean'];
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /** Nome mostrado nas interfaces. */
    public function publicName(): string
    {
        return $this->display_name ?: $this->name;
    }

    public function hasCustomBranding(): bool
    {
        return $this->logo_path !== null
            || $this->display_name !== null
            || $this->brand_color !== BrandPalette::DEFAULT_COLOR
            || $this->effectiveTheme() !== ThemePresets::DEFAULT;
    }

    /** Tema em uso: o salvo, se a personalização estiver ligada (1.21, T6). */
    public function effectiveTheme(): string
    {
        return Features::enabled($this, Features::CUSTOMIZATION) ? $this->theme : ThemePresets::DEFAULT;
    }

    public function effectiveTvTheme(): string
    {
        return Features::enabled($this, Features::CUSTOMIZATION) ? $this->tv_theme : 'dark';
    }

    /**
     * Marca pronta para qualquer interface (web, PWA, TV, Android).
     *
     * @return array<string, mixed>
     */
    public function branding(): array
    {
        return [
            'display_name' => $this->publicName(),
            'color' => $this->brand_color,
            'palette' => BrandPalette::from($this->brand_color, $this->effectiveTheme()),
            'tv_theme' => $this->effectiveTvTheme(),
            // Versão na URL invalida o cache do navegador quando o logo muda.
            'logo_url' => $this->logo_path === null ? null
                : "/api/v1/organizations/{$this->id}/branding/logo?v=".$this->logo_updated_at?->getTimestamp(),
        ];
    }
}
