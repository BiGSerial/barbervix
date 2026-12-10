<?php

namespace App\Domain\Access;

/**
 * Catálogo de permissões granulares.
 *
 * Fonte única da verdade: o front recebe a lista efetiva do usuário via /me
 * apenas para exibir/ocultar ações; toda checagem real acontece no servidor.
 * Novas permissões são adicionadas a cada entrega, junto com a regra que protegem.
 */
enum Permission: string
{
    case OrganizationManage = 'organization.manage';
    case UnitsView = 'units.view';
    case UnitsManage = 'units.manage';
    case MembersView = 'members.view';
    case MembersManage = 'members.manage';
    case AuditView = 'audit.view';
    case ServicesView = 'services.view';
    case ServicesManage = 'services.manage';
    case ProfessionalsView = 'professionals.view';
    case ProfessionalsManage = 'professionals.manage';
    case SchedulesManage = 'schedules.manage';
    case BlocksManage = 'blocks.manage';
    case AgendaOwn = 'agenda.own';
    case AgendaView = 'agenda.view';
    case AgendaManage = 'agenda.manage';
    case ClientsView = 'clients.view';
    case ClientsManage = 'clients.manage';
    case QueueView = 'queue.view';
    case QueueManage = 'queue.manage';
    case QueueCall = 'queue.call';
    case DisplaysManage = 'displays.manage';
    case TabsView = 'tabs.view';
    case TabsOwn = 'tabs.own';
    case TabsManage = 'tabs.manage';
    case TabsDiscount = 'tabs.discount';
    case TabsCancel = 'tabs.cancel';
    case CashOperate = 'cash.operate';
    case CashManage = 'cash.manage';
    case CommissionsOwn = 'commissions.own';
    case CommissionsView = 'commissions.view';
    case CommissionsManage = 'commissions.manage';
    case OfflineManage = 'offline.manage';
    case ProductsView = 'products.view';
    case ProductsManage = 'products.manage';
    case StockManage = 'stock.manage';
    case ReportsView = 'reports.view';
    case FinanceView = 'finance.view';
    case FinanceManage = 'finance.manage';
    case CounterpartiesView = 'counterparties.view';
    case CounterpartiesManage = 'counterparties.manage';
    case FiscalDocumentViewFull = 'fiscal.document.view_full';
    case FiscalManage = 'fiscal.manage';
    case LedgerManage = 'ledger.manage';
    case ContractsManage = 'contracts.manage';
    case DocumentsView = 'documents.view';
    case DocumentsManage = 'documents.manage';
    case ReconciliationManage = 'reconciliation.manage';
    case AccountingView = 'accounting.view';
    case AccountingExport = 'accounting.export';
    case AccountingClose = 'accounting.close';
    case AccountingReopen = 'accounting.reopen';
    case AccountingReview = 'accounting.review';
    case AccountingExportDocuments = 'accounting.export_documents';

    case NfseView = 'nfse.view';
    case NfseManage = 'nfse.manage';
    case NfseTransmit = 'nfse.transmit';
    case CheckoutIntegrations = 'checkout.integrations';

    public function label(): string
    {
        return match ($this) {
            self::OrganizationManage => 'Gerenciar organização',
            self::UnitsView => 'Ver unidades',
            self::UnitsManage => 'Cadastrar e alterar unidades',
            self::MembersView => 'Ver equipe',
            self::MembersManage => 'Cadastrar e alterar equipe e perfis',
            self::AuditView => 'Ver histórico',
            self::ServicesView => 'Ver serviços e preços',
            self::ServicesManage => 'Cadastrar serviços e preços',
            self::ProfessionalsView => 'Ver profissionais',
            self::ProfessionalsManage => 'Cadastrar profissionais',
            self::SchedulesManage => 'Definir horários, expedientes e folgas',
            self::BlocksManage => 'Bloquear horários e marcar feriados',
            self::AgendaOwn => 'Abrir a agenda (a própria, para profissionais)',
            self::AgendaView => 'Ver a agenda da unidade',
            self::AgendaManage => 'Agendar, remarcar e cancelar',
            self::ClientsView => 'Ver clientes e contatos',
            self::ClientsManage => 'Cadastrar e alterar clientes',
            self::QueueView => 'Ver a fila',
            self::QueueManage => 'Check-in, encaixe e controle da fila',
            self::QueueCall => 'Chamar e atender clientes da fila',
            self::DisplaysManage => 'Configurar o painel da TV',
            self::TabsView => 'Ver as comandas da unidade',
            self::TabsOwn => 'Ver e lançar serviços e produtos nas próprias comandas',
            self::TabsManage => 'Abrir, lançar itens, fechar e reabrir comandas',
            self::TabsDiscount => 'Dar desconto, cortesia e acréscimo',
            self::TabsCancel => 'Cancelar comandas',
            self::CashOperate => 'Abrir e fechar o caixa e registrar pagamentos',
            self::CashManage => 'Ver o esperado do caixa, estornar e fechar caixa de outra pessoa',
            self::CommissionsOwn => 'Ver a própria comissão',
            self::CommissionsView => 'Ver a comissão de todos',
            self::CommissionsManage => 'Definir regras de comissão',
            self::OfflineManage => 'Cadastrar aparelho de contingência e revisar o que foi feito offline',
            self::ProductsView => 'Ver produtos, preços e estoque',
            self::ProductsManage => 'Cadastrar produtos, preço e custo',
            self::StockManage => 'Dar entrada, contar e baixar estoque',
            self::ReportsView => 'Ver margem dos serviços e relatórios financeiros',
            self::FinanceView => 'Ver contas, painel financeiro e DRE',
            self::FinanceManage => 'Lançar contas, gastos fixos e dar baixa',
            self::CounterpartiesView => 'Ver contrapartes (clientes, fornecedores, tomadores) com documento mascarado',
            self::CounterpartiesManage => 'Cadastrar contrapartes e informar CPF/CNPJ',
            self::FiscalDocumentViewFull => 'Ver CPF/CNPJ completo (registrado no histórico)',
            self::FiscalManage => 'Cadastrar empresas (CNPJ) do estabelecimento e configuração fiscal',
            self::LedgerManage => 'Plano de contas, contas financeiras, aportes, empréstimos e transferências',
            self::ContractsManage => 'Ver e registrar vínculos e contratos dos profissionais',
            self::DocumentsView => 'Ver e baixar comprovantes e documentos',
            self::DocumentsManage => 'Anexar e descartar comprovantes e documentos',
            self::ReconciliationManage => 'Importar extratos e conferir com os lançamentos',
            self::AccountingView => 'Ver encerramentos mensais e o pacote do contador',
            self::AccountingExport => 'Gerar e baixar o pacote do contador',
            self::AccountingClose => 'Conferir, encerrar e disponibilizar o mês ao contador',
            self::AccountingReopen => 'Reabrir um mês encerrado (com motivo)',
            self::AccountingReview => 'Validar ou devolver o mês (contador)',
            self::AccountingExportDocuments => 'Incluir CPF/CNPJ das contrapartes no pacote do contador',
            self::NfseView => 'Ver rascunhos e notas de serviço (NFS-e)',
            self::NfseManage => 'Preparar e descartar rascunhos de NFS-e',
            self::NfseTransmit => 'Transmitir, cancelar e substituir NFS-e; gerenciar o certificado digital',
            self::CheckoutIntegrations => 'Conectar a conta da operadora de pagamento e vincular lojas e maquininhas',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $p) => $p->value, self::cases());
    }
}
