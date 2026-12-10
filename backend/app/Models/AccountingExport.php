<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Pacote do contador (1.31).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $closing_id
 * @property string $closing_version_id
 * @property int $version
 * @property string $status
 * @property string|null $path
 * @property int|null $size_bytes
 * @property string|null $sha256
 * @property array<string, mixed>|null $manifest
 * @property string|null $error
 * @property string|null $requested_by
 * @property bool $include_counterparty_documents
 * @property Carbon|null $ready_at
 * @property Carbon $expires_at
 * @property Carbon $created_at
 */
class AccountingExport extends Model
{
    use BelongsToOrganization, HasUuids;

    public const DISK = 'local';

    /** Retenção do arquivo gerado (pode ser gerado de novo a partir da versão encerrada). */
    public const RETENTION_DAYS = 30;

    /** Validade do link de download. */
    public const LINK_MINUTES = 15;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['include_counterparty_documents' => 'boolean', 'manifest' => 'array', 'ready_at' => 'datetime', 'expires_at' => 'datetime', 'size_bytes' => 'integer', 'version' => 'integer'];
    }
}
