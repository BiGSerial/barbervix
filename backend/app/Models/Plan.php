<?php

namespace App\Models;

use App\Models\Concerns\OnCentralConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Plano da BarberVix (1.38, PL). Limites null = sem limite. Nunca apagado, só desativado.
 *
 * @property string $id
 * @property string $name
 * @property int $monthly_price_cents
 * @property int|null $max_units
 * @property int|null $max_professionals
 * @property int|null $max_storage_mb
 * @property int|null $max_emails_month
 * @property bool $includes_customization
 * @property bool $active
 */
class Plan extends Model
{
    use HasUuids, OnCentralConnection;

    protected $fillable = ['name', 'monthly_price_cents', 'max_units', 'max_professionals', 'max_storage_mb', 'max_emails_month', 'includes_customization', 'active'];

    protected function casts(): array
    {
        return ['monthly_price_cents' => 'integer', 'max_units' => 'integer', 'max_professionals' => 'integer', 'max_storage_mb' => 'integer',
            'max_emails_month' => 'integer', 'includes_customization' => 'boolean', 'active' => 'boolean'];
    }
}
