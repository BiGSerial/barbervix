<?php

namespace App\Actions\Accounts;

use App\Actions\Members\GrantCheck;
use App\Actions\Professionals\SaveProfessional;
use App\Actions\Sites\PublicSite;
use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
use App\Exceptions\BusinessRuleException;
use App\Mail\JoinRequestDecidedMail;
use App\Mail\JoinRequestReceivedMail;
use App\Mail\MailBrand;
use App\Models\JoinRequest;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Unit;
use App\Models\User;
use App\Support\Links;
use App\Support\Tenancy\Subdomain;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Profissional com conta própria pede para entrar numa barbearia (1.37, J1–J8). A mesma conta pode
 * estar em várias barbearias; em cada uma, o vínculo (perfil e unidades) é decidido pela gerência.
 * Até aceitar, a pessoa não vê nada da barbearia, e a barbearia vê só o nome e o e-mail dela.
 */
final class JoinRequests
{
    public function __construct(
        private readonly PublicSite $site,
        private readonly TenantContext $context,
        private readonly GrantCheck $grants,
        private readonly AuditLogger $audit,
        private readonly SaveProfessional $saveProfessional,
    ) {}

    /** Aceita "minhabarbearia", "minhabarbearia.barbervix.com.br" ou o endereço completo. */
    public static function subdomainFrom(string $address): string
    {
        $value = strtolower(trim($address));
        $value = (string) preg_replace('#^[a-z]+://#', '', $value);
        $value = explode('/', $value)[0];
        $value = explode(':', $value)[0];

        return explode('.', $value)[0];
    }

    public function submit(User $user, string $address, ?string $message): JoinRequest
    {
        $org = $this->findOrganization(self::subdomainFrom($address));
        $already = $this->site->inside($org, fn () => Membership::query()->where('user_id', $user->id)->first());
        if ($already !== null) {
            throw new BusinessRuleException('member_exists', $already->status === Membership::STATUS_ACTIVE
                ? 'Você já faz parte desta equipe.' : 'Seu acesso a esta barbearia está desativado. Fale com a gerência.', 409);
        }

        $request = Tenancy::centralDb()->transaction(function () use ($user, $org, $message) {
            if (JoinRequest::query()->where('user_id', $user->id)->where('organization_id', $org->id)->where('status', JoinRequest::PENDING)->lockForUpdate()->exists()) {
                throw new BusinessRuleException('request_pending', 'Você já pediu para entrar nesta barbearia. Aguarde a resposta.', 409);
            }
            $message = $message === null ? null : trim((string) preg_replace('/\s+/', ' ', $message));

            return JoinRequest::create(['user_id' => $user->id, 'organization_id' => $org->id, 'message' => $message === '' ? null : $message]);
        });

        $this->site->inside($org, function () use ($org, $user, $request) {
            $this->audit->record('member.join_requested', $request, null, ['user_id' => $user->id], actorUserId: $user->id);
            $managers = Membership::query()->with('role')->where('status', Membership::STATUS_ACTIVE)->get()
                ->filter(fn (Membership $m) => $m->hasPermission(Permission::MembersManage))->pluck('user_id')->all();
            $brand = MailBrand::forOrganization($org);
            foreach (User::on(Tenancy::central())->whereKey($managers)->where('status', User::STATUS_ACTIVE)->get() as $manager) {
                Mail::to($manager->email)->send(new JoinRequestReceivedMail($user->name, $org->publicName(), Links::site($org, "/o/{$org->id}/equipe"), $brand));
            }
        });

        return $request->setRelation('organization', $org);
    }

    public function cancel(User $user, string $id): JoinRequest
    {
        return Tenancy::centralDb()->transaction(function () use ($user, $id) {
            $request = JoinRequest::query()->where('user_id', $user->id)->whereKey($id)->lockForUpdate()->first()
                ?? throw new BusinessRuleException('request_not_found', 'Pedido não encontrado.', 404);
            $this->assertPending($request);
            $request->forceFill(['status' => JoinRequest::CANCELLED, 'decided_at' => now()])->save();

            return $request;
        });
    }

    /**
     * J5: a gerência escolhe perfil e unidades (com as mesmas travas do convite) e, se quiser, já cria
     * o perfil de profissional ligado ao acesso.
     *
     * @param  list<string>  $unitIds
     */
    public function accept(Membership $actor, string $id, string $roleId, bool $allUnits, array $unitIds, ?string $professionalName): JoinRequest
    {
        $org = $this->context->organization();
        $role = $this->grants->findRole($roleId);
        $unitIds = $this->grants->authorize($actor, $role, $allUnits, $unitIds);
        if ($professionalName !== null && ! $actor->hasPermission(Permission::ProfessionalsManage)) {
            throw new BusinessRuleException('forbidden', 'Você não pode cadastrar profissionais.', 403);
        }

        $request = Tenancy::centralDb()->transaction(fn () => DB::transaction(function () use ($org, $id, $role, $allUnits, $unitIds, $professionalName, $actor) {
            $request = $this->lockForOrganization($org, $id);
            $this->assertPending($request);
            if (! $request->user->isActive()) {
                throw new BusinessRuleException('account_unavailable', 'Esta conta não está ativa.', 409);
            }
            if (Membership::query()->where('user_id', $request->user_id)->exists()) {
                $request->forceFill(['status' => JoinRequest::CANCELLED, 'decided_at' => now()])->save();
                throw new BusinessRuleException('member_exists', 'Esta pessoa já faz parte da equipe.', 409);
            }
            $membership = Membership::create(['user_id' => $request->user_id, 'role_id' => $role->id, 'all_units' => $allUnits, 'status' => Membership::STATUS_ACTIVE]);
            $membership->units()->sync($unitIds);
            $this->audit->record('member.created', $membership, null, [
                'user_id' => $request->user_id, 'role' => $role->key, 'all_units' => $allUnits, 'unit_ids' => $unitIds, 'origem' => 'pedido',
            ]);
            if ($professionalName !== null) {
                ($this->saveProfessional)(null, [
                    'display_name' => $professionalName, 'membership_id' => $membership->id,
                    'unit_ids' => $allUnits ? Unit::query()->where('status', 'active')->pluck('id')->all() : $unitIds,
                ]);
            }
            $request->forceFill(['status' => JoinRequest::ACCEPTED, 'decided_by' => $actor->user_id, 'decided_at' => now(), 'membership_id' => $membership->id])->save();
            $this->audit->record('member.join_accepted', $request, null, ['membership_id' => $membership->id]);

            return $request;
        }));

        Mail::to($request->user->email)->send(new JoinRequestDecidedMail(explode(' ', $request->user->name)[0], $org->publicName(), true, Links::site($org, '/entrar'), MailBrand::forOrganization($org)));

        return $request;
    }

    public function reject(Membership $actor, string $id): JoinRequest
    {
        $org = $this->context->organization();
        $request = Tenancy::centralDb()->transaction(function () use ($org, $id, $actor) {
            $request = $this->lockForOrganization($org, $id);
            $this->assertPending($request);
            $request->forceFill(['status' => JoinRequest::REJECTED, 'decided_by' => $actor->user_id, 'decided_at' => now()])->save();
            $this->audit->record('member.join_rejected', $request);

            return $request;
        });
        Mail::to($request->user->email)->send(new JoinRequestDecidedMail(explode(' ', $request->user->name)[0], $org->publicName(), false, Links::site($org, '/entrar'), MailBrand::forOrganization($org)));

        return $request;
    }

    private function findOrganization(string $subdomain): Organization
    {
        $org = preg_match(Subdomain::PATTERN, $subdomain) === 1 ? Subdomain::resolve($subdomain.'.'.config('tenancy.domain')) : null;
        if ($org === null || ! $org->isActive() || ! Tenancy::available($org)) {
            throw new BusinessRuleException('organization_not_found', 'Não achamos barbearia com esse endereço. Confira com a barbearia.', 404, ['address' => ['Endereço não encontrado.']]);
        }

        return $org;
    }

    private function lockForOrganization(Organization $org, string $id): JoinRequest
    {
        return JoinRequest::query()->with('user')->where('organization_id', $org->id)->whereKey($id)->lockForUpdate()->first()
            ?? throw new BusinessRuleException('request_not_found', 'Pedido não encontrado.', 404);
    }

    private function assertPending(JoinRequest $request): void
    {
        if ($request->status !== JoinRequest::PENDING) {
            throw new BusinessRuleException('request_closed', 'Este pedido já foi respondido.', 409);
        }
    }
}
