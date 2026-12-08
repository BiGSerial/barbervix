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
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $p) => $p->value, self::cases());
    }
}
