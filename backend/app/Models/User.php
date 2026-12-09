<?php

namespace App\Models;

use App\Models\Concerns\OnCentralConnection;
use App\Support\Security\BlindIndex;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property string $id
 * @property string $name
 * @property string $email
 * @property string $email_hash
 * @property string $status
 * @property bool $mirror espelho de perfil no banco da barbearia (ADR-0008), sem credenciais
 * @property bool $must_change_password
 * @property Carbon|null $last_login_at
 * @property array<string, mixed>|null $preferences
 * @property string|null $photo_path
 * @property Carbon|null $photo_updated_at
 * @property string $photo_visibility
 * @property Carbon|null $photo_visibility_at
 */
class User extends Authenticatable
{
    use HasApiTokens, HasUuids, Notifiable;
    use OnCentralConnection;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DISABLED = 'disabled';

    /** Padrões em memória, iguais aos do banco (evita atributo ausente após create()). */
    protected $attributes = [
        'must_change_password' => false,
        'status' => self::STATUS_ACTIVE,
        'preferences' => '{}',
        'photo_path' => null, // 1.19b
        'photo_updated_at' => null,
        'photo_visibility' => 'team',
    ];

    protected $fillable = ['name', 'email', 'password', 'must_change_password', 'status'];

    protected $hidden = ['password', 'remember_token', 'email_hash', 'photo_path'];

    protected function casts(): array
    {
        return [
            'email' => 'encrypted',
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'photo_updated_at' => 'datetime',
            'photo_visibility_at' => 'datetime',
            'must_change_password' => 'boolean',
            'mirror' => 'boolean',
            'password' => 'hashed',
            'preferences' => 'array',
        ];
    }

    /**
     * E-mail é guardado cifrado; o índice cego é atualizado junto, sempre.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (string $value) => [
                'email' => encrypt(BlindIndex::normalizeEmail($value), false),
                'email_hash' => app(BlindIndex::class)->email($value),
            ],
        );
    }

    public static function findByEmail(string $email): ?self
    {
        return static::query()->where('email_hash', app(BlindIndex::class)->email($email))->first();
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * Vínculos do próprio usuário em todas as organizações (seguro: filtrado por user_id).
     *
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class)->withoutGlobalScope('organization');
    }
}
