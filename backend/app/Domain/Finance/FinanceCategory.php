<?php

namespace App\Domain\Finance;

/**
 * Categorias fixas do financeiro (docs/etapa-1/financeiro.md). Fixas para o DRE ser sempre comparável.
 * Despesas (contas a pagar) e receitas avulsas (1.24) ficam no mesmo catálogo, separadas por direção.
 */
enum FinanceCategory: string
{
    // despesas
    case Staff = 'staff';
    case Rent = 'rent';
    case Utilities = 'utilities';
    case Maintenance = 'maintenance';
    case Marketing = 'marketing';
    case Services = 'services';
    case Taxes = 'taxes';
    case OtherExpense = 'other_expense';
    case Stock = 'stock';
    // receitas avulsas (1.24)
    case ChairRental = 'chair_rental';
    case EquipmentSale = 'equipment_sale';
    case OtherIncome = 'other_income';

    public function label(): string
    {
        return match ($this) {
            self::Staff => 'Pessoal (salários e encargos)',
            self::Rent => 'Aluguel e condomínio',
            self::Utilities => 'Água, luz, internet e telefone',
            self::Maintenance => 'Manutenção e equipamentos',
            self::Marketing => 'Marketing e divulgação',
            self::Services => 'Serviços contratados',
            self::Taxes => 'Impostos e taxas',
            self::OtherExpense => 'Outras despesas',
            self::Stock => 'Compra de estoque',
            self::ChairRental => 'Aluguel de cadeira',
            self::EquipmentSale => 'Venda de equipamento',
            self::OtherIncome => 'Outras receitas',
        };
    }

    public function direction(): string
    {
        return in_array($this, [self::ChairRental, self::EquipmentSale, self::OtherIncome], true) ? 'in' : 'out';
    }

    /** Grupo do DRE (F9): null = fora do resultado (compra de estoque). */
    public function group(): ?string
    {
        return match ($this) {
            self::Staff => 'staff',
            self::Rent, self::Utilities => 'occupancy',
            self::Maintenance, self::Marketing, self::Services, self::OtherExpense => 'operating',
            self::Taxes => 'taxes',
            self::Stock => null,
            self::ChairRental, self::EquipmentSale, self::OtherIncome => 'other_income',
        };
    }

    public function hint(): ?string
    {
        return match ($this) {
            self::Stock => 'Não entra no DRE: o custo do que foi vendido já é descontado na venda.',
            self::Staff => 'Ligue o salário à pessoa para descontar vales e consumo no pagamento.',
            default => null,
        };
    }

    /** @return list<self> */
    public static function of(string $direction): array
    {
        return array_values(array_filter(self::cases(), fn (self $c) => $c->direction() === $direction));
    }

    /** @return list<array{key: string, label: string, hint: string|null, in_dre: bool}> */
    public static function options(string $direction): array
    {
        return array_map(fn (self $c) => ['key' => $c->value, 'label' => $c->label(), 'hint' => $c->hint(), 'in_dre' => $c->group() !== null], self::of($direction));
    }
}
