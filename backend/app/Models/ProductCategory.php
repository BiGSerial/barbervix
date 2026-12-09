<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Categoria de produto da barbearia (1.20b): Bar, Loja, Insumo… Não é excluída: é desativada (C2).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property int $position
 * @property string $status
 */
class ProductCategory extends Model
{
    use BelongsToOrganization, HasUuids;

    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    public const DEFAULTS = ['Bar', 'Loja', 'Insumo'];

    public const MAX = 50;

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['status' => self::ACTIVE, 'position' => 0];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /** Barbearia nova começa com Bar, Loja e Insumo (C1). Chamar dentro do contexto da barbearia. */
    public static function createDefaults(): void
    {
        foreach (self::DEFAULTS as $i => $name) {
            self::query()->create(['name' => $name, 'position' => $i]);
        }
    }
}
