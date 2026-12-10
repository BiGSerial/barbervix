<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Fiscal\TaxId;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Empresa (CNPJ) do próprio estabelecimento (1.24a). Escopo do fechamento mensal, do pacote
 * contábil e da emissão fiscal. Uma organização pode ter várias (filiais ou CNPJs distintos).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $legal_name
 * @property string|null $trade_name
 * @property string $cnpj
 * @property string $tax_regime
 * @property string|null $municipal_registration
 * @property string|null $state_registration
 * @property string|null $street
 * @property string|null $number
 * @property string|null $complement
 * @property string|null $district
 * @property string|null $city
 * @property string|null $state
 * @property string|null $postal_code
 * @property string|null $city_ibge
 * @property string $status
 */
class FiscalEntity extends Model
{
    use BelongsToOrganization, HasUuids;

    public const REGIMES = [
        'unknown' => 'Não informado', 'mei' => 'MEI', 'simples_nacional' => 'Simples Nacional',
        'lucro_presumido' => 'Lucro Presumido', 'lucro_real' => 'Lucro Real',
    ];

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['tax_regime' => 'unknown', 'status' => 'active'];

    public function formattedCnpj(): string
    {
        return TaxId::format(TaxId::CNPJ, $this->cnpj);
    }

    public function label(): string
    {
        return ($this->trade_name ?: $this->legal_name).' · '.$this->formattedCnpj();
    }

    /** @return HasMany<Unit, $this> */
    public function units(): HasMany
    {
        return $this->hasMany(Unit::class);
    }
}
