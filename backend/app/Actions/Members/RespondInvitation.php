<?php

namespace App\Actions\Members;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Models\MemberInvitation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenancyIndex;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * A pessoa convidada aceita ou recusa (C11–C17). Ninguém entra numa equipe sem aceitar.
 *
 * O convite é localizado sem contexto (pelo código do link ou pelo e-mail da pessoa
 * logada) e o contexto passa a ser a barbearia dele, como no check-in pelo link.
 */
final class RespondInvitation
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
    ) {}

    /** Localiza pelo código do link e entra no contexto da barbearia. */
    public function findByToken(string $token): MemberInvitation
    {
        $invitation = strlen($token) === 48
            ? $this->context->withoutTenancy(fn () => MemberInvitation::query()->with(['role', 'units'])
                ->where('token_hash', MemberInvitation::hashToken($token))->first())
            : null;

        return $this->enter($invitation);
    }

    /**
     * Com banco por barbearia, o convite fica no banco de quem convidou: o índice central diz qual
     * (só para convites do e-mail da própria pessoa). Desconhecido: o mesmo 404 de sempre.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function inInvitingOrganization(User $user, string $invitationId, callable $callback): mixed
    {
        if (! Tenancy::enabled()) {
            return $callback();
        }
        $orgId = TenancyIndex::pendingInvitations((string) $user->email_hash)[$invitationId] ?? null;
        $organization = $orgId === null ? null : Organization::query()->whereKey($orgId)->first();
        if ($organization === null || ! Tenancy::available($organization)) {
            throw new BusinessRuleException('invalid_invite', 'Convite não encontrado. Confira o link ou peça um novo.', 404);
        }

        return Tenancy::run($organization, $callback);
    }

    /** Convite pendente para o e-mail da própria pessoa logada (C18). */
    public function findForUser(User $user, string $id): MemberInvitation
    {
        $invitation = $this->context->withoutTenancy(fn () => MemberInvitation::query()->with(['role', 'units'])
            ->where('id', $id)->where('email_hash', $user->email_hash)->first());

        return $this->enter($invitation);
    }

    /** C11: aceitar com a conta logada, que precisa ser a do e-mail convidado. */
    public function acceptAsUser(MemberInvitation $invitation, User $user): Membership
    {
        if ($user->email_hash !== $invitation->email_hash) {
            throw new BusinessRuleException('invite_other_account', 'Este convite é para outro e-mail. Saia e entre com a conta do e-mail convidado.', 403);
        }
        if (! $user->isActive()) {
            throw new BusinessRuleException('account_unavailable', 'Esta conta não pode aceitar convites. Fale com o suporte.', 403);
        }

        return $this->accept($invitation, fn () => $user);
    }

    /** C12: criar a conta pelo link (e-mail já verificado) e aceitar; a pessoa já entra logada. */
    public function registerAndAccept(MemberInvitation $invitation, string $name, string $password): Membership
    {
        $membership = $this->accept($invitation, function (MemberInvitation $locked) use ($name, $password) {
            if (User::query()->where('email_hash', $locked->email_hash)->lockForUpdate()->exists()) {
                throw new BusinessRuleException('account_exists', 'Você já tem conta no BarberVix. Entre com ela para aceitar o convite.', 409);
            }
            $user = User::create([
                'name' => $name,
                'email' => $locked->email,
                'password' => $password,
                'must_change_password' => false,
                'status' => User::STATUS_ACTIVE,
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();
            $this->audit->record('user.registered_by_invite', $user, actorUserId: $user->id);

            return $user;
        });

        $user = $membership->user;
        Auth::guard('web')->login($user);
        request()->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();
        $this->audit->record('auth.login', $user, actorUserId: $user->id);

        return $membership;
    }

    /** C17. */
    public function decline(MemberInvitation $invitation, ?User $user = null): MemberInvitation
    {
        return DB::transaction(function () use ($invitation, $user) {
            $locked = $this->lockOpen($invitation);
            $locked->forceFill(['status' => MemberInvitation::DECLINED, 'closed_at' => now()])->save();
            $this->audit->record('member.invite_declined', $locked, actorUserId: $user?->id);

            return $locked;
        });
    }

    /**
     * @param  callable(MemberInvitation): User  $resolveUser
     */
    private function accept(MemberInvitation $invitation, callable $resolveUser): Membership
    {
        $membership = DB::transaction(function () use ($invitation, $resolveUser) {
            $locked = $this->lockOpen($invitation);
            $user = $resolveUser($locked);

            // C15: já entrou por outro caminho → este convite deixa de valer (gravado antes do erro).
            if (Membership::query()->where('user_id', $user->id)->exists()) {
                $locked->forceFill(['status' => MemberInvitation::REVOKED, 'closed_at' => now()])->save();

                return null;
            }

            $membership = Membership::create([
                'user_id' => $user->id,
                'role_id' => $locked->role_id,
                'all_units' => $locked->all_units,
                'status' => Membership::STATUS_ACTIVE,
            ]);
            $unitIds = $locked->all_units ? [] : array_values($locked->units()->pluck('units.id')->all());
            $membership->units()->sync($unitIds);

            $locked->forceFill([
                'status' => MemberInvitation::ACCEPTED,
                'closed_at' => now(),
                'membership_id' => $membership->id,
            ])->save();

            $this->audit->record('member.created', $membership, null, [
                'user_id' => $user->id,
                'role' => $locked->role->key,
                'all_units' => $membership->all_units,
                'unit_ids' => $unitIds,
            ], actorUserId: $user->id);
            $this->audit->record('member.invite_accepted', $locked, null, ['membership_id' => $membership->id], actorUserId: $user->id);

            return $membership->setRelation('user', $user);
        });

        return $membership ?? throw new BusinessRuleException('member_exists', 'Você já faz parte desta equipe.', 409);
    }

    /** Trava o convite e confere que ainda está aberto (C13, C14). */
    private function lockOpen(MemberInvitation $invitation): MemberInvitation
    {
        $locked = MemberInvitation::query()->with(['role'])->lockForUpdate()->findOrFail($invitation->id);
        $status = $locked->effectiveStatus();
        if ($status === MemberInvitation::EXPIRED) {
            throw new BusinessRuleException('invite_expired', 'Este convite venceu. Peça um novo à barbearia.', 410);
        }
        if ($status !== MemberInvitation::PENDING) {
            throw new BusinessRuleException('invite_closed', 'Este convite já foi encerrado.', 409);
        }

        return $locked;
    }

    private function enter(?MemberInvitation $invitation): MemberInvitation
    {
        $organization = $invitation
            ? $this->context->withoutTenancy(fn () => Organization::query()
                ->where('id', $invitation->organization_id)->where('status', Organization::STATUS_ACTIVE)->first())
            : null;
        if (! $invitation || ! $organization) {
            throw new BusinessRuleException('invalid_invite', 'Convite não encontrado. Confira o link ou peça um novo.', 404);
        }
        $this->context->set($organization, null);

        return $invitation;
    }
}
