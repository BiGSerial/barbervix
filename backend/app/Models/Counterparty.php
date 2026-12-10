<?php

namespace App\Models;

use App\Domain\Counterparties\CounterpartyRole;
use App\Models\Concerns\BelongsToOrganization;
use App\Support\Fiscal\TaxId;
use App\Support\Security\BlindIndex;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Contraparte (1.24a): pessoa física ou jurídica com papéis múltiplos. Não é conta de login.
 * CPF/CNPJ, e-mail e telefone cifrados; busca exata pelo índice cego; listas mostram só a máscara.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $kind person|company
 * @property string $name
 * @property string|null $trade_name
 * @property string|null $tax_id_type
 * @property string|null $tax_id normalizado, cifrado em repouso
 * @property string|null $tax_id_hash
 * @property string|null $tax_id_hint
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
 * @property string|null $email
 * @property string|null $phone
 * @property list<string> $roles
 * @property string|null $client_id
 * @property string|null $professional_id
 * @property string|null $notes
 * @property string $status
 * @property-read Client|null $client
 * @property-read Professional|null $professional
 */
class Counterparty extends Model
{
    use BelongsToOrganization, HasUuids;

    public const ADDRESS = ['street', 'number', 'complement', 'district', 'city', 'state', 'postal_code', 'city_ibge'];

    protected $guarded = ['id', 'organization_id', 'tax_id_hash', 'email_hash', 'phone_hash'];

    protected $hidden = ['tax_id', 'tax_id_hash', 'email_hash', 'phone_hash'];

    protected $attributes = ['roles' => '[]', 'status' => 'active'];

    protected function casts(): array
    {
        return ['roles' => 'array', 'email' => 'encrypted', 'phone' => 'encrypted'];
    }

    /**
     * Grava o documento já validado e normalizado: cifra, índice cego e máscara juntos.
     * O tipo precisa estar preenchido antes (tax_id_type).
     *
     * @return Attribute<string|null, string|null>
     */
    protected function taxId(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value === null ? null : decrypt($value, false),
            set: function (?string $value, array $attributes) {
                $type = $attributes['tax_id_type'] ?? null;
                if ($value === null || $type === null) {
                    return ['tax_id' => null, 'tax_id_hash' => null, 'tax_id_hint' => null];
                }

                return [
                    'tax_id' => encrypt($value, false),
                    'tax_id_hash' => app(BlindIndex::class)->taxId((string) ($attributes['organization_id'] ?? app(TenantContext::class)->organizationId()), $type, $value),
                    'tax_id_hint' => TaxId::mask($type, $value),
                ];
            },
        );
    }

    /** @return Attribute<string|null, string|null> */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => [
            'email' => $value === null ? null : encrypt(BlindIndex::normalizeEmail($value), false),
            'email_hash' => $value === null ? null : app(BlindIndex::class)->email($value),
        ]);
    }

    /** @return Attribute<string|null, string|null> */
    protected function phone(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => [
            'phone' => $value === null ? null : encrypt($value, false),
            'phone_hash' => $value === null ? null : app(BlindIndex::class)->phone($value),
        ]);
    }

    public function hasRole(CounterpartyRole $role): bool
    {
        return in_array($role->value, $this->roles, true);
    }

    public function maskedTaxId(): ?string
    {
        return $this->tax_id_hint;
    }

    public function formattedTaxId(): ?string
    {
        $value = $this->tax_id;

        return $value === null || $this->tax_id_type === null ? null : TaxId::format($this->tax_id_type, $value);
    }

    /** Endereço fiscal completo o bastante para documento fiscal (logradouro, município IBGE, UF e CEP). */
    public function hasFiscalAddress(): bool
    {
        return $this->street !== null && $this->city_ibge !== null && $this->state !== null && $this->postal_code !== null;
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<Professional, $this> */
    public function professional(): BelongsTo
    {
        return $this->belongsTo(Professional::class);
    }
}
