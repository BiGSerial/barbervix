<?php

namespace App\Domain\Ledger;

/**
 * Natureza do lançamento (1.24b, ADR-0010). Diz o que o fato é, não só para onde o dinheiro foi:
 * entrada de dinheiro não é necessariamente receita, saída não é necessariamente despesa.
 *
 * result: sinal permitido no resultado (+ receita, − custo/despesa, 0 sem efeito, ± ambos).
 * cash:   sinal permitido no caixa (+ entra, − sai, 0 sem efeito, ± ambos).
 */
enum LedgerNature: string
{
    case SaleService = 'sale_service';
    case SaleProduct = 'sale_product';
    case OtherRevenue = 'other_revenue';
    case StaffConsumption = 'staff_consumption';
    case FinancialIncome = 'financial_income';
    case PartnerShare = 'partner_share';
    case Commission = 'commission';
    case Bonus = 'bonus';
    case CogsProduct = 'cogs_product';
    case CogsSupply = 'cogs_supply';
    case CardFee = 'card_fee';
    case Expense = 'expense';
    case FinancialExpense = 'financial_expense';
    case ProLabore = 'pro_labore';
    case SalesReceipt = 'sales_receipt';
    case ReceivableReceipt = 'receivable_receipt';
    case BillPayment = 'bill_payment';
    case Payout = 'payout';
    case Advance = 'advance';
    case CapitalContribution = 'capital_contribution';
    case LoanIn = 'loan_in';
    case LoanRepayment = 'loan_repayment';
    case ProfitDistribution = 'profit_distribution';
    case TransferIn = 'transfer_in';
    case TransferOut = 'transfer_out';
    case CashDrawer = 'cash_drawer';
    case Adjustment = 'adjustment';
    case Chargeback = 'chargeback';

    public function label(): string
    {
        return match ($this) {
            self::SaleService => 'Venda de serviço',
            self::SaleProduct => 'Venda de produto',
            self::OtherRevenue => 'Outra receita',
            self::StaffConsumption => 'Consumo da equipe',
            self::FinancialIncome => 'Receita financeira (juros/desconto obtido)',
            self::PartnerShare => 'Cota-parte de profissional-parceiro',
            self::Commission => 'Comissão',
            self::Bonus => 'Bonificação',
            self::CogsProduct => 'Custo da mercadoria vendida',
            self::CogsSupply => 'Material usado no serviço',
            self::CardFee => 'Taxa de cartão/operadora',
            self::Expense => 'Despesa',
            self::FinancialExpense => 'Despesa financeira (juros/multa/tarifa)',
            self::ProLabore => 'Pró-labore',
            self::SalesReceipt => 'Recebimento de comanda',
            self::ReceivableReceipt => 'Recebimento de venda a prazo ou cartão',
            self::BillPayment => 'Pagamento de conta',
            self::Payout => 'Acerto com profissional',
            self::Advance => 'Adiantamento (vale)',
            self::CapitalContribution => 'Aporte de sócio',
            self::LoanIn => 'Empréstimo recebido',
            self::LoanRepayment => 'Pagamento de empréstimo',
            self::ProfitDistribution => 'Distribuição de lucros',
            self::TransferIn => 'Transferência recebida',
            self::TransferOut => 'Transferência enviada',
            self::CashDrawer => 'Reforço ou sangria do caixa',
            self::Adjustment => 'Ajuste',
            self::Chargeback => 'Contestação/estorno externo',
        };
    }

    public function chartKey(): string
    {
        return match ($this) {
            self::SaleService => 'revenue.services',
            self::SaleProduct => 'revenue.products',
            self::OtherRevenue => 'revenue.other',
            self::StaffConsumption => 'revenue.staff_consumption',
            self::FinancialIncome => 'revenue.financial',
            self::PartnerShare => 'deduction.partner_share',
            self::Commission => 'cost.commissions',
            self::Bonus => 'cost.bonus',
            self::CogsProduct => 'cost.products',
            self::CogsSupply => 'cost.supplies',
            self::CardFee => 'cost.card_fees',
            self::Expense => 'expense.other',
            self::FinancialExpense => 'expense.financial',
            self::ProLabore => 'expense.pro_labore',
            self::SalesReceipt => 'nonresult.sales_receipt',
            self::ReceivableReceipt => 'nonresult.receivable_receipt',
            self::BillPayment => 'nonresult.bill_payment',
            self::Payout => 'nonresult.payout',
            self::Advance => 'nonresult.advance',
            self::CapitalContribution => 'nonresult.capital',
            self::LoanIn, self::LoanRepayment => 'nonresult.loan',
            self::ProfitDistribution => 'nonresult.distribution',
            self::TransferIn, self::TransferOut => 'nonresult.transfer',
            self::CashDrawer => 'nonresult.cash_drawer',
            self::Adjustment => 'nonresult.adjustment',
            self::Chargeback => 'nonresult.chargeback',
        };
    }

    /** @return array{result: string, cash: string} '+', '-', '0' ou '±' */
    public function effects(): array
    {
        return match ($this) {
            self::SaleService, self::SaleProduct, self::OtherRevenue, self::StaffConsumption, self::FinancialIncome => ['result' => '+', 'cash' => '0'],
            self::PartnerShare, self::Commission, self::Bonus, self::CogsProduct, self::CogsSupply, self::CardFee, self::Expense, self::FinancialExpense => ['result' => '-', 'cash' => '0'],
            self::ProLabore => ['result' => '-', 'cash' => '-'],
            self::SalesReceipt, self::CapitalContribution, self::LoanIn, self::TransferIn => ['result' => '0', 'cash' => '+'],
            self::ReceivableReceipt => ['result' => '0', 'cash' => '±'], // estorno a descontar sai
            self::BillPayment, self::Payout, self::Advance, self::LoanRepayment, self::ProfitDistribution, self::TransferOut, self::Chargeback => ['result' => '0', 'cash' => '-'],
            self::CashDrawer => ['result' => '0', 'cash' => '±'],
            self::Adjustment => ['result' => '±', 'cash' => '±'],
        };
    }

    /** Naturezas que a barbearia lança à mão (o resto nasce das operações). */
    public function isManual(): bool
    {
        return in_array($this, [self::OtherRevenue, self::FinancialIncome, self::FinancialExpense, self::ProLabore, self::CapitalContribution,
            self::LoanIn, self::LoanRepayment, self::ProfitDistribution, self::Adjustment, self::Expense], true);
    }

    /** @return list<array{key: string, label: string, result: string, cash: string}> */
    public static function manualOptions(): array
    {
        return array_values(array_map(fn (self $n) => ['key' => $n->value, 'label' => $n->label()] + $n->effects(),
            array_filter(self::cases(), fn (self $n) => $n->isManual())));
    }
}
