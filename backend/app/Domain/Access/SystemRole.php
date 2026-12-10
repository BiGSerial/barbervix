<?php

namespace App\Domain\Access;

/**
 * Perfis padrão criados em toda organização. Perfis personalizados ficam para
 * entrega futura (ver docs/etapa-1/1.1-fundacao.md, Limitações).
 */
enum SystemRole: string
{
    case Owner = 'owner';
    case Manager = 'manager';
    case Cashier = 'cashier';
    case Professional = 'professional';
    case Viewer = 'viewer';
    case Accountant = 'accountant';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Proprietário',
            self::Manager => 'Gerente',
            self::Cashier => 'Recepção/Caixa',
            self::Professional => 'Profissional',
            self::Viewer => 'Consulta',
            self::Accountant => 'Contador',
        };
    }

    /** @return list<Permission> */
    public function permissions(): array
    {
        return match ($this) {
            // validar/devolver o mês é do contador (1.30): o proprietário não valida o próprio fechamento
            self::Owner => self::allBut(Permission::AccountingReview),
            self::Manager => [
                Permission::UnitsView, Permission::UnitsManage,
                Permission::MembersView, Permission::MembersManage,
                Permission::AuditView,
                Permission::ServicesView, Permission::ServicesManage,
                Permission::ProfessionalsView, Permission::ProfessionalsManage,
                Permission::SchedulesManage, Permission::BlocksManage,
                Permission::AgendaOwn, Permission::AgendaView, Permission::AgendaManage, Permission::ClientsView, Permission::ClientsManage,
                Permission::QueueView, Permission::QueueManage, Permission::QueueCall, Permission::DisplaysManage,
                Permission::TabsView, Permission::TabsOwn, Permission::TabsManage, Permission::TabsDiscount, Permission::TabsCancel,
                Permission::CashOperate, Permission::CashManage,
                Permission::CommissionsOwn, Permission::CommissionsView, Permission::CommissionsManage, Permission::OfflineManage,
                Permission::ProductsView, Permission::ProductsManage, Permission::StockManage, Permission::ReportsView,
                Permission::FinanceView, Permission::FinanceManage,
                Permission::CounterpartiesView, Permission::CounterpartiesManage, Permission::FiscalDocumentViewFull, Permission::LedgerManage, Permission::ContractsManage,
                Permission::DocumentsView, Permission::DocumentsManage, Permission::ReconciliationManage,
                Permission::AccountingView, Permission::AccountingExport, Permission::AccountingClose,
                Permission::NfseView, Permission::NfseManage, Permission::NfseTransmit, Permission::CheckoutIntegrations,
            ],
            self::Cashier => [
                Permission::UnitsView, Permission::MembersView,
                Permission::ServicesView, Permission::ProfessionalsView, Permission::BlocksManage,
                Permission::AgendaOwn, Permission::AgendaView, Permission::AgendaManage, Permission::ClientsView, Permission::ClientsManage,
                Permission::QueueView, Permission::QueueManage,
                Permission::TabsView, Permission::TabsOwn, Permission::TabsManage, Permission::CashOperate, Permission::ProductsView,
                Permission::CounterpartiesView, Permission::CounterpartiesManage,
            ],
            self::Professional => [Permission::UnitsView, Permission::ServicesView, Permission::ProfessionalsView, Permission::AgendaOwn, Permission::QueueView, Permission::QueueCall, Permission::TabsOwn, Permission::CommissionsOwn],
            self::Viewer => [Permission::UnitsView, Permission::MembersView, Permission::ServicesView, Permission::ProfessionalsView, Permission::AgendaOwn, Permission::AgendaView, Permission::QueueView, Permission::TabsView, Permission::ProductsView],
            // 1.30: consulta, exporta, valida e devolve; não opera caixa nem altera registros
            self::Accountant => [Permission::UnitsView, Permission::FinanceView, Permission::ReportsView, Permission::CounterpartiesView, Permission::ProductsView,
                Permission::CommissionsView, Permission::DocumentsView, Permission::AccountingView, Permission::AccountingExport, Permission::AccountingReview, Permission::NfseView],
        };
    }

    /** @return list<Permission> */
    private static function allBut(Permission $excluded): array
    {
        $out = [];
        foreach (Permission::cases() as $p) {
            if ($p !== $excluded) {
                $out[] = $p;
            }
        }

        return $out;
    }
}
