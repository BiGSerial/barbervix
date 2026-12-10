<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Documento recebido pela distribuição do ADN (NFS-e, eventos), XML cifrado.
 *
 * @property string $id
 * @property string $fiscal_entity_id
 * @property string $environment
 * @property int $nsu
 * @property string|null $access_key
 * @property string $document_type
 * @property string|null $event_type
 * @property string $xml
 * @property string $xml_sha256
 * @property Carbon|null $generated_at
 * @property string|null $document_id
 * @property Carbon $created_at
 */
class NfseReceivedDocument extends Model
{
    use BelongsToOrganization, HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'organization_id'];

    protected $hidden = ['xml'];

    protected function casts(): array
    {
        return ['xml' => 'encrypted', 'nsu' => 'integer', 'generated_at' => 'datetime'];
    }
}
