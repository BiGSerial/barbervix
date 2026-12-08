<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Security\BlindIndex;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Convite para a equipe de uma barbearia (1.1c). E-mail cifrado + índice cego;
 * do código do link só o hash é guardado.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string $email
 * @property string $email_hash
 * @property string $role_id
 * @property bool $all_units
 * @property string $token_hash
 * @property string $status
 * @property Carbon $expires_at
 * @property string|null $invited_by
 * @property string|null $membership_id
 * @property Carbon|null $closed_at
 * @property Carbon $created_at
 * @property-read Role $role
 * @property-read Collection<int, Unit> $units
 */
class MemberInvitation extends Model
{
    use BelongsToOrganization, HasUuids;

    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const REVOKED = 'revoked';

    public const EXPIRED = 'expired';

    public const VALID_DAYS = 7;

    protected $fillable = ['name', 'email', 'role_id', 'all_units', 'token_hash', 'status', 'expires_at', 'invited_by'];

    protected $hidden = ['email_hash', 'token_hash'];

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return [
            'email' => 'encrypted',
            'all_units' => 'boolean',
            'expires_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** @return Attribute<string, string> */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (string $value) => [
                'email' => encrypt(BlindIndex::normalizeEmail($value), false),
                'email_hash' => app(BlindIndex::class)->email($value),
            ],
        );
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Situação vista por quem consulta: pendente com validade vencida aparece como vencido. */
    public function effectiveStatus(): string
    {
        return $this->status === self::PENDING && $this->expires_at->isPast() ? self::EXPIRED : $this->status;
    }

    public function isOpen(): bool
    {
        return $this->effectiveStatus() === self::PENDING;
    }

    /** E-mail mascarado para a página pública do convite (ex.: jo***@exemplo.com). */
    public function maskedEmail(): string
    {
        [$local, $domain] = array_pad(explode('@', $this->email, 2), 2, '');

        return mb_substr($local, 0, min(2, mb_strlen($local))).'***@'.$domain;
    }

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class)->withoutGlobalScope('organization');
    }

    /** @return BelongsToMany<Unit, $this> */
    public function units(): BelongsToMany
    {
        return $this->belongsToMany(Unit::class, 'member_invitation_units')->withoutGlobalScope('organization');
    }
}
