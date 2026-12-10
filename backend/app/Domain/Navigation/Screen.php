<?php

namespace App\Domain\Navigation;

use App\Domain\Access\Permission;
use App\Models\Membership;
use App\Models\Professional;

/**
 * Telas da área da equipe. O servidor decide quais aparecem para cada pessoa
 * (a interface só desenha a lista recebida) e qual é a tela inicial.
 */
enum Screen: string
{
    case Home = 'home';
    case Agenda = 'agenda';
    case Queue = 'queue';
    case Tabs = 'tabs';
    case Cash = 'cash';
    case Finance = 'finance';
    case Products = 'products';
    case Commissions = 'commissions';
    case Earnings = 'earnings';
    case MySchedule = 'my_schedule';
    case Margins = 'margins';
    case Attendance = 'attendance';
    case Accounting = 'accounting';
    case CommissionRules = 'commission_rules';
    case Offline = 'offline';
    case Clients = 'clients';
    case Services = 'services';
    case Professionals = 'professionals';
    case TimeBlocks = 'time_blocks';
    case Units = 'units';
    case Members = 'members';
    case Audit = 'audit';
    case Branding = 'branding';
    case Displays = 'displays';
    case Counterparties = 'counterparties';
    case FiscalEntities = 'fiscal_entities';
    case PaymentIntegrations = 'payment_integrations';

    public function label(): string
    {
        return match ($this) {
            self::Home => 'Início',
            self::Agenda => 'Agenda',
            self::Queue => 'Fila',
            self::Tabs => 'Comandas',
            self::Cash => 'Caixa',
            self::Finance => 'Financeiro',
            self::Products => 'Produtos',
            self::Commissions => 'Comissões',
            self::Earnings => 'Meus ganhos',
            self::MySchedule => 'Meus horários',
            self::Margins => 'Margem dos serviços',
            self::Attendance => 'Atendimento',
            self::Accounting => 'Contabilidade',
            self::CommissionRules => 'Regras de comissão',
            self::Offline => 'Contingência offline',
            self::Clients => 'Clientes',
            self::Services => 'Serviços',
            self::Professionals => 'Profissionais',
            self::TimeBlocks => 'Folgas e bloqueios',
            self::Units => 'Unidades',
            self::Members => 'Equipe',
            self::Audit => 'Histórico',
            self::Branding => 'Marca da barbearia',
            self::Displays => 'Painel da TV',
            self::Counterparties => 'Contrapartes',
            self::FiscalEntities => 'Empresas (CNPJ)',
            self::PaymentIntegrations => 'Maquininhas e Pix',
        };
    }

    public function path(): string
    {
        return match ($this) {
            self::Home => 'inicio',
            self::Agenda => 'agenda',
            self::Queue => 'fila',
            self::Tabs => 'comandas',
            self::Cash => 'caixa',
            self::Finance => 'financeiro',
            self::Products => 'produtos',
            self::Commissions => 'comissoes',
            self::Earnings => 'meus-ganhos',
            self::MySchedule => 'meus-horarios',
            self::Margins => 'margens',
            self::Attendance => 'atendimento',
            self::Accounting => 'contabilidade',
            self::CommissionRules => 'configuracoes/comissao',
            self::Offline => 'configuracoes/offline',
            self::Clients => 'clientes',
            self::Services => 'servicos',
            self::Professionals => 'profissionais',
            self::TimeBlocks => 'folgas-e-bloqueios',
            self::Units => 'unidades',
            self::Members => 'equipe',
            self::Audit => 'auditoria',
            self::Branding => 'configuracoes/marca',
            self::Displays => 'configuracoes/painel',
            self::Counterparties => 'contrapartes',
            self::FiscalEntities => 'configuracoes/empresas',
            self::PaymentIntegrations => 'configuracoes/pagamentos',
        };
    }

    /** Agrupamento no menu. */
    public function section(): string
    {
        return match ($this) {
            self::Branding, self::Displays, self::CommissionRules, self::Offline, self::Units, self::Members, self::Audit, self::FiscalEntities, self::PaymentIntegrations => 'settings',
            default => 'main',
        };
    }

    /** Permissão exigida; null = qualquer pessoa ativa da organização. */
    public function permission(): ?Permission
    {
        return match ($this) {
            self::Home => null,
            self::Agenda => Permission::AgendaOwn,
            self::Queue => Permission::QueueView,
            self::Tabs => Permission::TabsOwn,
            self::Cash => Permission::CashOperate,
            self::Finance => Permission::FinanceView,
            self::Products => Permission::ProductsView,
            self::Commissions => Permission::CommissionsView, // gerência (1.14); o profissional usa "Meus ganhos"
            self::Earnings => Permission::CommissionsOwn,
            self::MySchedule => null, // vale o vínculo com o cadastro de profissional (1.19, H1)
            self::Margins => Permission::ReportsView,
            self::Attendance => Permission::ReportsView,
            self::Accounting => Permission::AccountingView,
            self::CommissionRules => Permission::CommissionsManage,
            self::Offline => Permission::QueueManage,
            self::Clients => Permission::ClientsView,
            self::Services => Permission::ServicesView,
            self::Professionals => Permission::ProfessionalsView,
            self::TimeBlocks => Permission::ProfessionalsView,
            self::Units => Permission::UnitsView,
            self::Members => Permission::MembersView,
            self::Audit => Permission::AuditView,
            self::Branding => Permission::OrganizationManage,
            self::Displays => Permission::DisplaysManage,
            self::Counterparties => Permission::CounterpartiesView,
            self::FiscalEntities => Permission::FiscalManage,
            self::PaymentIntegrations => Permission::CheckoutIntegrations,
        };
    }

    /** Pode ser escolhida como tela inicial? */
    public function canBeStartPage(): bool
    {
        return ! in_array($this, [self::Branding, self::Displays, self::CommissionRules, self::Offline, self::FiscalEntities, self::PaymentIntegrations], true);
    }

    /** @return list<self> */
    public static function availableTo(Membership $membership): array
    {
        // "Meus ganhos" e "Meus horários" só para quem tem profissional vinculado (1.14, 1.19).
        $linked = Professional::query()->withoutGlobalScope('organization')->where('membership_id', $membership->id)->exists();

        return array_values(array_filter(
            self::cases(),
            fn (self $s) => $membership->isActive()
                && ($s->permission() === null || $membership->hasPermission($s->permission()))
                && (! in_array($s, [self::Earnings, self::MySchedule], true) || $linked),
        ));
    }

    /** Tela inicial: a preferida pela pessoa, se ela tiver acesso; senão a primeira disponível. */
    public static function startFor(Membership $membership, ?string $preferred): ?self
    {
        $available = array_values(array_filter(self::availableTo($membership), fn (self $s) => $s->canBeStartPage()));
        $wanted = $preferred === null ? null : self::tryFrom($preferred);

        if ($wanted !== null && in_array($wanted, $available, true)) {
            return $wanted;
        }

        return $available[0] ?? null;
    }
}
