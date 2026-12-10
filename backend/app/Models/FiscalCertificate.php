<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Certificado A1 da empresa para a NFS-e (assinatura XMLDSig e mTLS). PFX e senha cifrados com
 * FISCAL_CERT_KEY; nunca serializados.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $fiscal_entity_id
 * @property string $mode own|delegated
 * @property string $pkcs12
 * @property string $password
 * @property string $holder_name
 * @property string $holder_document
 * @property string $holder_type
 * @property string $serial
 * @property string $issuer
 * @property string $fingerprint_sha256
 * @property Carbon $valid_from
 * @property Carbon $valid_to
 * @property string $status
 * @property string|null $revoked_reason
 * @property string|null $uploaded_by
 * @property Carbon $created_at
 */
class FiscalCertificate extends Model
{
    use BelongsToOrganization, HasUuids;

    public const ACTIVE = 'active';

    protected $guarded = ['id', 'organization_id'];

    protected $hidden = ['pkcs12', 'password'];

    protected function casts(): array
    {
        return ['valid_from' => 'datetime', 'valid_to' => 'datetime'];
    }

    public static function activeFor(string $fiscalEntityId): ?self
    {
        return self::query()->where('fiscal_entity_id', $fiscalEntityId)->where('status', self::ACTIVE)->first();
    }

    public function usable(): bool
    {
        return $this->status === self::ACTIVE && $this->valid_to->isFuture() && $this->valid_from->isPast();
    }
}
