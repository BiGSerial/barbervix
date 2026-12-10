<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Rascunho de DPS (1.32a): XML validado no XSD oficial, **sem assinatura e não transmitido**.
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
 * @property-read Tab $tab
 * @property-read Unit $unit
 */
class NfseDocument extends Model
{
    use BelongsToOrganization, HasUuids;

    public const PREPARED = 'prepared';

    public const DISCARDED = 'discarded';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['xml' => 'encrypted', 'competence' => 'date', 'discarded_at' => 'datetime', 'number' => 'integer', 'service_cents' => 'integer', 'discount_cents' => 'integer'];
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
