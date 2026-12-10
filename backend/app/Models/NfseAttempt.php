<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Trilha técnica das chamadas ao Sistema Nacional: só metadados (operação, HTTP, códigos, tempo).
 * Sem XML, sem CPF/CNPJ de terceiros, sem credenciais.
 *
 * @property string $id
 * @property string|null $document_id
 * @property string $fiscal_entity_id
 * @property string $operation
 * @property string $environment
 * @property int|null $http_status
 * @property string $outcome
 * @property string|null $codes
 * @property int $duration_ms
 * @property Carbon $created_at
 */
class NfseAttempt extends Model
{
    use BelongsToOrganization, HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['http_status' => 'integer', 'duration_ms' => 'integer'];
    }
}
