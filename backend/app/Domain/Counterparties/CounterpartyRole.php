<?php

namespace App\Domain\Counterparties;

/**
 * Papéis de uma contraparte (1.24a). Uma pessoa pode acumular vários: o cliente atendido pode ser
 * também o pagador e o tomador fiscal; ou não (pagamento por terceiro, empresa tomadora).
 */
enum CounterpartyRole: string
{
    case Client = 'client';
    case Payer = 'payer';
    case TaxTaker = 'tax_taker';
    case Professional = 'professional';
    case Employee = 'employee';
    case Supplier = 'supplier';
    case ServiceProvider = 'service_provider';
    case Partner = 'partner';
    case Creditor = 'creditor';
    case Debtor = 'debtor';
    case Beneficiary = 'beneficiary';

    public function label(): string
    {
        return match ($this) {
            self::Client => 'Cliente',
            self::Payer => 'Pagador',
            self::TaxTaker => 'Tomador fiscal',
            self::Professional => 'Profissional',
            self::Employee => 'Funcionário',
            self::Supplier => 'Fornecedor',
            self::ServiceProvider => 'Prestador de serviços',
            self::Partner => 'Sócio',
            self::Creditor => 'Credor',
            self::Debtor => 'Devedor',
            self::Beneficiary => 'Beneficiário',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $r) => $r->value, self::cases());
    }

    /** @return list<array{key: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $r) => ['key' => $r->value, 'label' => $r->label()], self::cases());
    }
}
