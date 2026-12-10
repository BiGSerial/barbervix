<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Maquininha da conta, ligada a uma unidade. Reserva exclusiva (current_attempt_id único).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $account_id
 * @property string|null $unit_id
 * @property string $external_id
 * @property string $label
 * @property string|null $operating_mode
 * @property string $status available|reserved|busy|offline|unknown|disabled
 * @property string|null $current_attempt_id
 * @property Carbon|null $reserved_until
 */
class PaymentTerminal extends Model
{
    use BelongsToOrganization, HasUuids;

    public const LABELS = ['available' => 'Livre', 'reserved' => 'Reservada', 'busy' => 'Em uso', 'offline' => 'Sem conexão', 'unknown' => 'Situação incerta', 'disabled' => 'Desativada'];

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['reserved_until' => 'datetime'];
    }
}
