<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * DPS/NFS-e. prepared = rascunho validado no XSD, sem assinatura; queued/submitting = assinada,
 * transmissão em curso; unknown = transmitida sem resposta confiável (consultar antes de qualquer
 * nova tentativa); authorized = NFS-e gerada pelo Sistema Nacional (XML autorizado guardado);
 * rejected = recusada (códigos do governo); cancel_pending/cancelled = evento de cancelamento;
 * replaced = substituída por outra NFS-e (evento gerado pelo governo).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $fiscal_entity_id
 * @property string $unit_id
 * @property string $tab_id
 * @property string $environment
 * @property string $series
 * @property int $number
 * @property string $dps_id
 * @property Carbon $competence
 * @property string $status
 * @property int $service_cents
 * @property int $discount_cents
 * @property string $schema_version
 * @property string $xml cifrado em repouso (pode conter CPF/CNPJ do tomador)
 * @property string $xml_sha256
 * @property string|null $discard_reason
 * @property string|null $prepared_by
 * @property string|null $discarded_by
 * @property Carbon|null $discarded_at
 * @property Carbon $created_at
 * @property string|null $signed_xml
 * @property string|null $signed_sha256
 * @property string|null $authorized_xml
 * @property string|null $authorized_sha256
 * @property string|null $access_key
 * @property string|null $nfse_number
 * @property Carbon|null $authorized_at
 * @property Carbon|null $submitted_at
 * @property int $attempts
 * @property string|null $last_error_code
 * @property string|null $last_error_message
 * @property string|null $replaces_document_id
 * @property string|null $replace_reason_code
 * @property string|null $replace_reason
 * @property string|null $cancel_reason_code
 * @property string|null $cancel_reason
 * @property Carbon|null $cancelled_at
 * @property string|null $certificate_id
 * @property-read Tab $tab
 * @property-read Unit $unit
 */
class NfseDocument extends Model
{
    use BelongsToOrganization, HasUuids;

    public const PREPARED = 'prepared';

    public const DISCARDED = 'discarded';

    public const QUEUED = 'queued';

    public const SUBMITTING = 'submitting';

    public const UNKNOWN = 'unknown';

    public const AUTHORIZED = 'authorized';

    public const REJECTED = 'rejected';

    public const CANCEL_PENDING = 'cancel_pending';

    public const CANCELLED = 'cancelled';

    public const REPLACED = 'replaced';

    /** Estados que prendem a comanda (índice único parcial no banco). */
    public const LIVE = [self::PREPARED, self::QUEUED, self::SUBMITTING, self::UNKNOWN, self::AUTHORIZED, self::CANCEL_PENDING];

    public const LABELS = [
        self::PREPARED => 'Rascunho validado (não transmitido)', self::DISCARDED => 'Descartado', self::QUEUED => 'Na fila de transmissão',
        self::SUBMITTING => 'Transmitindo', self::UNKNOWN => 'Sem resposta: consultando o Sistema Nacional', self::AUTHORIZED => 'Autorizada',
        self::REJECTED => 'Recusada pelo Sistema Nacional', self::CANCEL_PENDING => 'Cancelamento em andamento', self::CANCELLED => 'Cancelada',
        self::REPLACED => 'Substituída',
    ];

    protected $hidden = ['xml', 'signed_xml', 'authorized_xml'];

    public static function liveForTab(string $tabId): ?self
    {
        return self::query()->where('tab_id', $tabId)->whereIn('status', self::LIVE)->first();
    }

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['xml' => 'encrypted', 'signed_xml' => 'encrypted', 'authorized_xml' => 'encrypted', 'competence' => 'date', 'discarded_at' => 'datetime',
            'authorized_at' => 'datetime', 'submitted_at' => 'datetime', 'cancelled_at' => 'datetime', 'number' => 'integer', 'service_cents' => 'integer',
            'discount_cents' => 'integer', 'attempts' => 'integer'];
    }

    /** @return BelongsTo<Tab, $this> */
    public function tab(): BelongsTo
    {
        return $this->belongsTo(Tab::class);
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
