<?php

namespace App\Actions\Home;

use App\Domain\Access\Permission;
use App\Models\Membership;
use App\Models\Unit;
use App\Models\User;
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
        if ($this->context->can(Permission::MembersManage)) {
            $actions[] = ['key' => 'add_member', 'label' => 'Adicionar pessoa', 'path' => 'equipe?novo=1'];
        }
        if ($this->context->can(Permission::UnitsManage)) {
            $actions[] = ['key' => 'add_unit', 'label' => 'Nova unidade', 'path' => 'unidades?novo=1'];
        }

        $stats = [];
        if ($this->context->can(Permission::UnitsView)) {
            $stats[] = ['key' => 'units', 'label' => 'Unidades ativas', 'value' => $activeUnits->count(), 'path' => 'unidades'];
        }
        if ($this->context->can(Permission::MembersView)) {
            $stats[] = ['key' => 'team', 'label' => 'Pessoas na equipe', 'value' => $teamSize, 'path' => 'equipe'];
        }

        return [
            'greeting' => $greeting.', '.strtok($user->name, ' ').'!',
            'setup' => [
                'steps' => $steps,
                'completed' => count(array_filter($steps, fn ($s) => $s['done'])),
                'total' => count($steps),
            ],
            'quick_actions' => $actions,
            'stats' => $stats,
        ];
    }
}
