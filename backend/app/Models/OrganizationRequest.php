<?php

namespace App\Models;

use App\Models\Concerns\OnCentralConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pedido de cadastro de barbearia feito pela página do BarberVix (1.37). A Vixforge aprova no painel.
 *
 * @property string $id
 * @property string $user_id
 * @property string $name
 * @property string $subdomain
 * @property string|null $city
 * @property string $status
 * @property string|null $organization_id
 * @property string|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $reason
 * @property Carbon $created_at
 * @property-read User $user
 */
class OrganizationRequest extends Model
{
    use HasUuids, OnCentralConnection;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    protected $guarded = [];

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::PENDING => 'Em análise',
            self::APPROVED => 'Aprovada',
            self::REJECTED => 'Não aprovada',
            default => 'Cancelada',
        };
    }
}
