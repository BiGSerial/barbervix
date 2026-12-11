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
    // A ordem dos casos é a ordem do menu, agrupada por section().
    // Dia a dia
    case MyDay = 'my_day';
    case Home = 'home';
    case Agenda = 'agenda';
    case Queue = 'queue';
    case Tabs = 'tabs';
    case Cash = 'cash';
    case Earnings = 'earnings';
    case MySchedule = 'my_schedule';
    case MyProfile = 'my_profile';
    // Cadastros
    case Clients = 'clients';
    case Services = 'services';
    case Products = 'products';
    case Professionals = 'professionals';
    case TimeBlocks = 'time_blocks';
    case Counterparties = 'counterparties';
    // Gestão
    case Finance = 'finance';
    case Commissions = 'commissions';
    case Accounting = 'accounting';
    case Margins = 'margins';
    case Attendance = 'attendance';
    // Configurações
    case Units = 'units';
    case Members = 'members';
    case CommissionRules = 'commission_rules';
    case FiscalEntities = 'fiscal_entities';
    case PaymentIntegrations = 'payment_integrations';
    case Branding = 'branding';
    case Displays = 'displays';
    case Offline = 'offline';
    case Audit = 'audit';

    public function label(): string
    {
        return match ($this) {
            self::MyDay => 'Meu dia',
            self::MyProfile => 'Meu perfil',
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
            self::MyDay => 'meu-dia',
            self::MyProfile => 'meu-perfil',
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

    /** Grupos do menu, na ordem de exibição, com o título de cada um (null = sem título). */
    public const SECTIONS = [
        'main' => null,
        'records' => 'Cadastros',
        'management' => 'Gestão',
        'settings' => 'Configurações',
    ];

    /** Agrupamento no menu (chave de SECTIONS). */
    public function section(): string
    {
        return match ($this) {
            self::MyDay, self::Home, self::Agenda, self::Queue, self::Tabs, self::Cash, self::Earnings, self::MySchedule, self::MyProfile => 'main',
            self::Clients, self::Services, self::Products, self::Professionals, self::TimeBlocks, self::Counterparties => 'records',
            self::Finance, self::Commissions, self::Accounting, self::Margins, self::Attendance => 'management',
            self::Units, self::Members, self::CommissionRules, self::FiscalEntities, self::PaymentIntegrations,
            self::Branding, self::Displays, self::Offline, self::Audit => 'settings',
        };
    }

    public function sectionLabel(): ?string
    {
        return self::SECTIONS[$this->section()];
    }

    /** Permissão exigida; null = qualquer pessoa ativa da organização. */
    public function permission(): ?Permission
    {
        return match ($this) {
            self::Home => null,
            self::MyDay => Permission::QueueCall, // e o vínculo com o cadastro de profissional (1.36)
            self::MyProfile => null, // vale o vínculo com o cadastro de profissional (1.36)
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

    /** Telas que só existem para quem tem cadastro de profissional. */
    private const PERSONAL = [self::MyDay, self::Earnings, self::MySchedule, self::MyProfile];

    /** Telas da unidade inteira que o profissional sem gestão não vê (o espaço dele substitui). */
    private const UNIT_WIDE = [self::Home, self::Queue, self::Services, self::Professionals, self::TimeBlocks, self::Units];

    /** Atende, mas não gerencia a unidade: vê só o que é dele (1.36). */
    public static function isOwnOnly(Membership $membership): bool
    {
        return ! $membership->hasPermission(Permission::AgendaView) && ! $membership->hasPermission(Permission::QueueManage);
    }

    /** Pode ser escolhida como tela inicial? */
    public function canBeStartPage(): bool
    {
        return ! in_array($this, [self::Branding, self::Displays, self::CommissionRules, self::Offline, self::FiscalEntities, self::PaymentIntegrations], true);
    }

    /** @return list<self> */
    public static function availableTo(Membership $membership): array
    {
        // "Meus ganhos", "Meus horários", "Meu dia" e "Meu perfil" só para quem tem profissional vinculado (1.14, 1.19, 1.36).
        $linked = Professional::query()->withoutGlobalScope('organization')->where('membership_id', $membership->id)
            ->where('status', Professional::STATUS_ACTIVE)->exists();
        // 1.36, S2: quem só atende tem o próprio espaço; telas da unidade inteira saem do menu.
        $ownOnly = $linked && self::isOwnOnly($membership);

        return array_values(array_filter(
            self::cases(),
            fn (self $s) => $membership->isActive()
                && ($s->permission() === null || $membership->hasPermission($s->permission()))
                && (! in_array($s, self::PERSONAL, true) || $linked)
                && (! $ownOnly || ! in_array($s, self::UNIT_WIDE, true)),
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
