<?php

namespace App\Models;

use App\Domain\Branding\BrandPalette;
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
 */
class Organization extends Model
{
    use HasUuids;

    public const STATUS_ACTIVE = 'active';

    protected $fillable = ['name', 'slug', 'status'];

    protected $attributes = [
        'brand_color' => BrandPalette::DEFAULT_COLOR,
    ];

    protected function casts(): array
    {
        return ['logo_updated_at' => 'datetime', 'pricing' => 'array'];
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
            || $this->brand_color !== BrandPalette::DEFAULT_COLOR;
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
            'palette' => BrandPalette::from($this->brand_color),
            // Versão na URL invalida o cache do navegador quando o logo muda.
            'logo_url' => $this->logo_path === null ? null
                : "/api/v1/organizations/{$this->id}/branding/logo?v=".$this->logo_updated_at?->getTimestamp(),
        ];
    }
}
