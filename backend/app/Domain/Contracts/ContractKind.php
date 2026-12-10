<?php

namespace App\Domain\Contracts;

/**
 * Vínculo do profissional com a barbearia (1.24c). Decide como o valor devido por um atendimento
 * entra no resultado. Classificação gerencial: o enquadramento tributário é do contador.
 */
enum ContractKind: string
{
    case Employee = 'employee';
    case Partner = 'partner';
    case ChairRenter = 'chair_renter';
    case ServiceProvider = 'service_provider';
    case OwnerPartner = 'owner_partner';
    case Pending = 'pending';

    public function label(): string
    {
        return match ($this) {
            self::Employee => 'Empregado (CLT)',
            self::Partner => 'Profissional-parceiro (Lei 13.352/2016)',
            self::ChairRenter => 'Locatário de cadeira',
            self::ServiceProvider => 'Prestador de serviço',
            self::OwnerPartner => 'Sócio que atende',
            self::Pending => 'Pendente de classificação',
        };
    }

    /** Como chamar o valor devido por atendimento. */
    public function shareLabel(): string
    {
        return match ($this) {
            self::Partner => 'Cota-parte',
            self::ChairRenter => 'Valor do locatário',
            self::ServiceProvider => 'Repasse ao prestador',
            self::OwnerPartner => 'Remuneração do sócio',
            default => 'Comissão',
        };
    }

    /** @return list<array{key: string, label: string, share_label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $k) => ['key' => $k->value, 'label' => $k->label(), 'share_label' => $k->shareLabel()], self::cases());
    }
}
