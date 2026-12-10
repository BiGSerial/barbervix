<?php

namespace App\Domain\Ledger;

use App\Domain\Finance\FinanceCategory;
use App\Models\ChartAccount;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Plano de contas gerencial (1.24b, ADR-0010). As contas do sistema têm chave fixa para o DRE ser
 * sempre comparável; a barbearia pode criar subcontas para detalhar (herdam natureza e grupo).
 * Gerencial: não substitui o plano de contas da escrituração contábil oficial.
 */
final class ChartOfAccounts
{
    /** key => [código, nome, natureza, grupo do DRE] */
    public const DEFAULTS = [
        'revenue.services' => ['1.1', 'Receita de serviços', 'revenue', 'services_revenue'],
        'revenue.products' => ['1.2', 'Receita de produtos', 'revenue', 'products_revenue'],
        'revenue.chair_rental' => ['1.3', 'Aluguel de cadeira', 'revenue', 'other_revenue'],
        'revenue.equipment_sale' => ['1.4', 'Venda de equipamento', 'revenue', 'other_revenue'],
        'revenue.other' => ['1.5', 'Outras receitas', 'revenue', 'other_revenue'],
        'revenue.staff_consumption' => ['1.6', 'Consumo da equipe', 'revenue', 'staff_consumption'],
        'revenue.financial' => ['1.7', 'Juros e descontos obtidos', 'revenue', 'financial'],
        'deduction.partner_share' => ['2.1', 'Cotas-partes de profissionais-parceiros', 'deduction', 'partner_share'],
        'deduction.chair_renter_share' => ['2.2', 'Valores de locatários de cadeira', 'deduction', 'partner_share'],
        'cost.products' => ['3.1', 'Custo das mercadorias vendidas', 'cost', 'cogs_products'],
        'cost.supplies' => ['3.2', 'Material usado nos serviços', 'cost', 'cogs_supplies'],
        'cost.commissions' => ['3.3', 'Comissões', 'cost', 'commissions'],
        'cost.provider_commissions' => ['3.4', 'Repasses a prestadores de serviço', 'cost', 'commissions'],
        'cost.bonus' => ['3.5', 'Bonificações', 'cost', 'commissions'],
        'cost.card_fees' => ['3.6', 'Taxas de cartão e operadoras', 'cost', 'card_fees'],
        'expense.staff' => ['4.1', 'Salários e encargos', 'expense', 'staff'],
        'expense.pro_labore' => ['4.2', 'Pró-labore', 'expense', 'administrative'],
        'expense.partner_remuneration' => ['4.3', 'Remuneração de sócios que atendem', 'expense', 'administrative'],
        'expense.rent' => ['4.4', 'Aluguel e condomínio', 'expense', 'occupancy'],
        'expense.utilities' => ['4.5', 'Água, luz, internet e telefone', 'expense', 'occupancy'],
        'expense.maintenance' => ['4.6', 'Manutenção e equipamentos', 'expense', 'operating'],
        'expense.marketing' => ['4.7', 'Marketing e divulgação', 'expense', 'operating'],
        'expense.services' => ['4.8', 'Serviços contratados', 'expense', 'administrative'],
        'expense.taxes' => ['4.9', 'Impostos e taxas', 'expense', 'taxes'],
        'expense.other' => ['4.10', 'Outras despesas', 'expense', 'operating'],
        'expense.financial' => ['4.11', 'Juros, multas e tarifas', 'expense', 'financial'],
        'expense.bad_debt' => ['4.12', 'Perdas com fiado e recebíveis', 'expense', 'financial'],
        'nonresult.stock_purchase' => ['5.1', 'Compra de estoque', 'non_result', null],
        'nonresult.advance' => ['5.2', 'Adiantamentos e vales', 'non_result', null],
        'nonresult.capital' => ['5.3', 'Aportes dos sócios', 'non_result', null],
        'nonresult.loan' => ['5.4', 'Empréstimos', 'non_result', null],
        'nonresult.distribution' => ['5.5', 'Distribuição de lucros', 'non_result', null],
        'nonresult.transfer' => ['5.6', 'Transferências entre contas', 'non_result', null],
        'nonresult.sales_receipt' => ['5.7', 'Recebimentos de comandas', 'non_result', null],
        'nonresult.receivable_receipt' => ['5.8', 'Recebimentos de vendas a prazo e cartão', 'non_result', null],
        'nonresult.bill_payment' => ['5.9', 'Pagamentos de contas', 'non_result', null],
        'nonresult.payout' => ['5.10', 'Acertos com profissionais', 'non_result', null],
        'nonresult.cash_drawer' => ['5.11', 'Reforço e sangria do caixa', 'non_result', null],
        'nonresult.adjustment' => ['5.12', 'Ajustes', 'non_result', null],
        'nonresult.chargeback' => ['5.13', 'Contestações e estornos externos', 'non_result', null],
    ];

    public const NATURES = ['revenue' => 'Receita', 'deduction' => 'Dedução da receita', 'cost' => 'Custo', 'expense' => 'Despesa', 'non_result' => 'Sem efeito no resultado'];

    /** @var array<string, array<string, string>> organização => key => id (reiniciado a cada requisição/job: ver forget) */
    private static array $cache = [];

    /** Conta de despesa do sistema para cada categoria fixa do financeiro (1.23). */
    public static function forCategory(FinanceCategory $category): string
    {
        return match ($category) {
            FinanceCategory::Staff => 'expense.staff',
            FinanceCategory::Rent => 'expense.rent',
            FinanceCategory::Utilities => 'expense.utilities',
            FinanceCategory::Maintenance => 'expense.maintenance',
            FinanceCategory::Marketing => 'expense.marketing',
            FinanceCategory::Services => 'expense.services',
            FinanceCategory::Taxes => 'expense.taxes',
            FinanceCategory::OtherExpense => 'expense.other',
            FinanceCategory::Stock => 'nonresult.stock_purchase',
            FinanceCategory::ChairRental => 'revenue.chair_rental',
            FinanceCategory::EquipmentSale => 'revenue.equipment_sale',
            FinanceCategory::OtherIncome => 'revenue.other',
        };
    }

    public static function id(string $key, ?string $organizationId = null): string
    {
        $org = $organizationId ?? app(TenantContext::class)->organizationId();
        if (! isset(self::$cache[$org][$key])) {
            $find = fn () => ChartAccount::query()->withoutGlobalScope('organization')->where('organization_id', $org)->where('key', $key)->value('id');
            $id = $find();
            if ($id === null) {
                self::seedRaw($org);
                $id = $find() ?? throw new LogicException("Conta {$key} inexistente.");
            }
            self::$cache[$org][$key] = (string) $id;
        }

        return self::$cache[$org][$key];
    }

    public static function forget(): void
    {
        self::$cache = [];
    }

    /** Cria as contas do sistema que faltam na organização do contexto (idempotente). */
    public static function seedDefaults(): void
    {
        self::seedRaw(app(TenantContext::class)->organizationId());
    }

    /** Sem modelo nem contexto: usado também pelas migrações. */
    public static function seedRaw(string $organizationId): void
    {
        $now = now();
        foreach (self::DEFAULTS as $key => [$code, $name, $nature, $group]) {
            DB::table('chart_accounts')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'key' => $key, 'code' => $code, 'name' => $name,
                'nature' => $nature, 'dre_group' => $group, 'system' => true, 'active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
}
