<?php

namespace App\Actions\Home;

use App\Domain\Access\Permission;
use App\Models\Appointment;
use App\Models\Membership;
use App\Models\Professional;
use App\Models\Service;
use App\Models\TimeOffRequest;
use App\Models\Unit;
use App\Models\UnitHour;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * Tela de Início: saudação, atalhos e passo a passo de configuração.
 * Tudo decidido aqui, conforme as permissões de quem está vendo.
 */
final class BuildHome
{
    public function __construct(private readonly TenantContext $context) {}

    /** @return array<string, mixed> */
    public function __invoke(User $user): array
    {
        $org = $this->context->organization();
        $units = Unit::query()->get();
        $activeUnits = $units->where('status', Unit::STATUS_ACTIVE);
        $teamSize = Membership::query()->where('status', Membership::STATUS_ACTIVE)->count();

        $timezone = $activeUnits->first()->timezone ?? 'America/Sao_Paulo';
        $hour = CarbonImmutable::now($timezone)->hour;
        $greeting = $hour < 12 ? 'Bom dia' : ($hour < 18 ? 'Boa tarde' : 'Boa noite');

        $steps = [];
        if ($this->context->can(Permission::OrganizationManage)) {
            $steps[] = [
                'key' => 'branding',
                'title' => 'Deixe com a cara da sua barbearia',
                'description' => 'Logo, cor e nome que seus clientes vão ver.',
                'done' => $org->hasCustomBranding(),
                'path' => 'configuracoes/marca',
            ];
        }
        if ($this->context->can(Permission::UnitsManage)) {
            $steps[] = [
                'key' => 'unit_location',
                'title' => 'Marque a localização da unidade',
                'description' => 'Ela libera o botão "Cheguei" para o cliente que estiver na porta.',
                'done' => $activeUnits->isNotEmpty() && $activeUnits->every(fn (Unit $u) => $u->latitude !== null),
                'path' => 'unidades',
            ];
        }
        if ($this->context->can(Permission::SchedulesManage)) {
            $unitsWithHours = UnitHour::query()->distinct()->pluck('unit_id')->all();
            $steps[] = [
                'key' => 'unit_hours',
                'title' => 'Informe o horário de funcionamento',
                'description' => 'A agenda só oferece horários em que a unidade está aberta.',
                'done' => $activeUnits->isNotEmpty() && $activeUnits->every(fn (Unit $u) => in_array($u->id, $unitsWithHours, true)),
                'path' => 'unidades',
            ];
        }
        $activeProfessionals = Professional::query()->where('status', Professional::STATUS_ACTIVE)->pluck('id');
        if ($this->context->can(Permission::ServicesManage)) {
            $steps[] = [
                'key' => 'services',
                'title' => 'Cadastre seus serviços',
                'description' => 'Corte, barba, sobrancelha… com preço e quanto tempo levam.',
                'done' => Service::query()->where('status', Service::STATUS_ACTIVE)->exists(),
                'path' => 'servicos',
            ];
        }
        if ($this->context->can(Permission::ProfessionalsManage)) {
            $steps[] = [
                'key' => 'professionals',
                'title' => 'Cadastre quem atende',
                'description' => 'Os profissionais que aparecem na agenda e no painel.',
                'done' => $activeProfessionals->isNotEmpty(),
                'path' => 'profissionais',
            ];
        }
        if ($this->context->can(Permission::SchedulesManage)) {
            $withSchedule = WorkSchedule::query()->where('kind', WorkSchedule::WORK)->distinct()->pluck('professional_id');
            $steps[] = [
                'key' => 'schedules',
                'title' => 'Defina o expediente de cada profissional',
                'description' => 'Dias e horários de trabalho, com as pausas.',
                'done' => $activeProfessionals->isNotEmpty() && $activeProfessionals->diff($withSchedule)->isEmpty(),
                'path' => 'profissionais',
            ];
        }
        if ($this->context->can(Permission::MembersManage)) {
            $steps[] = [
                'key' => 'team',
                'title' => 'Chame sua equipe',
                'description' => 'Cada pessoa entra com o próprio acesso e só vê o que precisa.',
                'done' => $teamSize > 1,
                'path' => 'equipe',
            ];
        }

        $actions = [];
        if (Professional::query()->where('membership_id', $this->context->membership()->id)->where('status', Professional::STATUS_ACTIVE)->exists()) {
            $actions[] = ['key' => 'my_schedule', 'label' => 'Meus horários', 'path' => 'meus-horarios']; // 1.19
        }
        if ($this->context->can(Permission::AgendaManage)) {
            $actions[] = ['key' => 'add_appointment', 'label' => 'Novo agendamento', 'path' => 'agenda?novo=1'];
        }
        if ($this->context->can(Permission::BlocksManage)) {
            $actions[] = ['key' => 'add_block', 'label' => 'Bloquear horário', 'path' => 'folgas-e-bloqueios?novo=1'];
        }
        if ($this->context->can(Permission::ServicesManage)) {
            $actions[] = ['key' => 'add_service', 'label' => 'Novo serviço', 'path' => 'servicos?novo=1'];
        }
        if ($this->context->can(Permission::ProfessionalsManage)) {
            $actions[] = ['key' => 'add_professional', 'label' => 'Novo profissional', 'path' => 'profissionais?novo=1'];
        }
        if ($this->context->can(Permission::MembersManage)) {
            $actions[] = ['key' => 'add_member', 'label' => 'Convidar pessoa', 'path' => 'equipe?novo=1'];
        }
        if ($this->context->can(Permission::UnitsManage)) {
            $actions[] = ['key' => 'add_unit', 'label' => 'Nova unidade', 'path' => 'unidades?novo=1'];
        }

        // 1.34: tarefas de rotina do dono, cada uma abre um passo a passo.
        $routine = array_values(array_filter([
            $this->context->can(Permission::CashOperate) ? ['key' => 'cash', 'label' => 'Abrir ou fechar o caixa', 'hint' => 'Contar o troco de manhã e conferir a gaveta no fim do dia.', 'path' => 'caixa'] : null,
            $this->context->can(Permission::StockManage) ? ['key' => 'receive_goods', 'label' => 'Receber mercadoria', 'hint' => 'Chegou compra do fornecedor? Dê entrada nos produtos e lance a conta.', 'path' => 'produtos?receber=1'] : null,
            $this->context->can(Permission::CommissionsManage) ? ['key' => 'pay_professional', 'label' => 'Pagar profissional', 'hint' => 'O sistema calcula o valor e gera o recibo para assinar.', 'path' => 'comissoes?pagar=1'] : null,
            $this->context->can(Permission::AccountingClose) ? ['key' => 'accountant', 'label' => 'Entregar o mês ao contador', 'hint' => 'Conferir, encerrar e liberar o pacote do mês.', 'path' => 'financeiro?area=accountant&ver=closing'] : null,
        ]));

        $stats = [];
        if ($this->context->can(Permission::AgendaView)) {
            $accessible = $this->context->accessibleUnitIds();
            $tz = $activeUnits->first()->timezone ?? 'America/Sao_Paulo';
            $today = CarbonImmutable::now($tz)->startOfDay();
            $stats[] = ['key' => 'appointments_today', 'label' => 'Agendamentos hoje', 'path' => 'agenda',
                'value' => Appointment::query()->where('status', Appointment::SCHEDULED)
                    ->when($accessible !== null, fn ($q) => $q->whereIn('unit_id', $accessible ?? []))
                    ->where('starts_at', '>=', $today)->where('starts_at', '<', $today->addDay())->count()];
        }
        if ($this->context->can(Permission::UnitsView)) {
            $stats[] = ['key' => 'units', 'label' => 'Unidades ativas', 'value' => $activeUnits->count(), 'path' => 'unidades'];
        }
        if ($this->context->can(Permission::ProfessionalsView)) {
            $stats[] = ['key' => 'professionals', 'label' => 'Profissionais ativos', 'value' => $activeProfessionals->count(), 'path' => 'profissionais'];
        }
        if ($this->context->can(Permission::ServicesView)) {
            $stats[] = ['key' => 'services', 'label' => 'Serviços oferecidos', 'value' => Service::query()->where('status', Service::STATUS_ACTIVE)->count(), 'path' => 'servicos'];
        }
        if ($this->context->can(Permission::MembersView)) {
            $stats[] = ['key' => 'team', 'label' => 'Pessoas na equipe', 'value' => $teamSize, 'path' => 'equipe'];
        }
        if ($this->context->can(Permission::SchedulesManage)) {
            // 1.19, H16: pedidos de folga aguardando a gerência.
            $pendingTimeOff = TimeOffRequest::query()->where('status', TimeOffRequest::PENDING)->count();
            if ($pendingTimeOff > 0) {
                array_unshift($stats, ['key' => 'time_off_pending', 'label' => $pendingTimeOff === 1 ? 'Pedido de folga para decidir' : 'Pedidos de folga para decidir',
                    'value' => $pendingTimeOff, 'path' => 'folgas-e-bloqueios?pedidos=1']);
            }
        }

        return [
            'greeting' => $greeting.', '.strtok($user->name, ' ').'!',
            'setup' => [
                'steps' => $steps,
                'completed' => count(array_filter($steps, fn ($s) => $s['done'])),
                'total' => count($steps),
            ],
            'quick_actions' => $actions,
            'routine' => $routine,
            'stats' => $stats,
        ];
    }
}
