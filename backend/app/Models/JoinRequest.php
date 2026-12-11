<?php

namespace App\Models;

use App\Models\Concerns\OnCentralConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pedido de um profissional para entrar na equipe de uma barbearia (1.37). Fica no central porque
 * a pessoa ainda não tem vínculo; quem decide é a gerência da barbearia.
 *
 * @property string $id
 * @property string $user_id
 * @property string $organization_id
 * @property string|null $message
 * @property string $status
 * @property string|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $membership_id
 * @property Carbon $created_at
 * @property-read User $user
 * @property-read Organization $organization
 */
class JoinRequest extends Model
{
    use HasUuids, OnCentralConnection;

    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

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

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::PENDING => 'Aguardando a barbearia',
            self::ACCEPTED => 'Aceito',
            self::REJECTED => 'Não aceito',
            default => 'Cancelado',
        };
    }
}
