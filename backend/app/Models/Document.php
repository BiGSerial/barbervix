<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Comprovante ou documento privado (1.27). O arquivo fica em disco privado com nome gerado; o título
 * nunca leva CPF/CNPJ. Só é servido pela API, com download auditado.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $unit_id
 * @property string|null $fiscal_entity_id
 * @property string $kind
 * @property string|null $attachable_type
 * @property string|null $attachable_id
 * @property Carbon|null $competence
 * @property string $title
 * @property string $extension
 * @property string $mime
 * @property int $size_bytes
 * @property string $sha256
 * @property string $path
 * @property Carbon $retention_until
 * @property string|null $uploaded_by
 * @property Carbon|null $discarded_at
 * @property string|null $discarded_by
 * @property string|null $discard_reason
 * @property Carbon|null $purged_at
 * @property Carbon $created_at
 * @property-read Unit|null $unit
 * @property-read User|null $uploader
 */
class Document extends Model
{
    use BelongsToOrganization, HasUuids;

    public const DISK = 'local';

    public const KINDS = ['receipt' => 'Comprovante', 'invoice' => 'Nota fiscal', 'contract' => 'Contrato', 'statement' => 'Extrato', 'other' => 'Outro'];

    public const ATTACHABLES = ['bill', 'receivable', 'ledger_entry', 'counterparty', 'contract'];

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'competence' => 'date', 'retention_until' => 'date', 'discarded_at' => 'datetime', 'purged_at' => 'datetime', 'size_bytes' => 'integer',
        ];
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function downloadName(): string
    {
        return $this->title.'.'.$this->extension;
    }
}
