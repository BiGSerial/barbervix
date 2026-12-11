<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Security\BlindIndex;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Cliente da barbearia. Telefone e e-mail cifrados; busca exata pelo índice cego.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string|null $display_name
 * @property string|null $phone E.164
 * @property string|null $phone_hash
 * @property string|null $email
 * @property string|null $email_hash
 * @property string $status
 * @property string|null $created_by
 * @property string|null $photo_path
 * @property Carbon|null $photo_updated_at
 * @property Carbon|null $photo_consent_at
 * @property string|null $photo_consent_by
 * @property Carbon|null $site_signup_at
 * @property Carbon|null $contact_consent_at
 * @property Carbon|null $deletion_requested_at
 */
class Client extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $fillable = ['name', 'display_name', 'phone', 'email', 'status', 'created_by'];

    protected $hidden = ['phone_hash', 'email_hash', 'photo_path'];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return ['phone' => 'encrypted', 'email' => 'encrypted', 'photo_updated_at' => 'datetime', 'photo_consent_at' => 'datetime', 'site_signup_at' => 'datetime', 'contact_consent_at' => 'datetime', 'deletion_requested_at' => 'datetime'];
    }

    /**
     * O valor já chega normalizado (Phone::normalize).
     *
     * @return Attribute<string|null, string|null>
     */
    protected function phone(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => [
                'phone' => $value === null ? null : encrypt($value, false),
                'phone_hash' => $value === null ? null : app(BlindIndex::class)->phone($value),
            ],
        );
    }

    /** @return Attribute<string|null, string|null> */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => [
                'email' => $value === null ? null : encrypt(BlindIndex::normalizeEmail($value), false),
                'email_hash' => $value === null ? null : app(BlindIndex::class)->email($value),
            ],
        );
    }

    /** @return HasMany<Appointment, $this> */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }
}
