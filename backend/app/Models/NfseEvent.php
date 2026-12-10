<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Pedido de registro de evento da NFS-e (cancelamento). Pedido e evento devolvido cifrados.
 *
 * @property string $id
 * @property string $document_id
 * @property string $type
 * @property string $request_id
 * @property string $status pending|registered|rejected|unknown
 * @property string $request_xml
 * @property string|null $event_xml
 * @property string|null $error_code
 * @property string|null $error_message
 * @property string|null $requested_by
 * @property Carbon $created_at
 */
class NfseEvent extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $guarded = ['id', 'organization_id'];

    protected $hidden = ['request_xml', 'event_xml'];

    protected function casts(): array
    {
        return ['request_xml' => 'encrypted', 'event_xml' => 'encrypted'];
    }
}
