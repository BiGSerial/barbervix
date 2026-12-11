<?php

namespace App\Actions\Accounts;

use App\Actions\Platform\ManageOrganizations;
use App\Exceptions\BusinessRuleException;
use App\Mail\OrganizationRequestMail;
use App\Mail\PlatformNoticeMail;
use App\Models\OrganizationRequest;
use App\Models\User;
use App\Support\Links;
use App\Support\Platform\PlatformAdmin;
use App\Support\Tenancy\Subdomain;
use App\Support\Tenancy\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Mail;

/**
 * Pedido de cadastro de barbearia (1.37, B1–B6): quem tem conta pede; a Vixforge aprova no painel e a
 * barbearia nasce com essa conta como proprietária (sem senha provisória). Sem cobrança nem plano.
 */
final class OrganizationRequests
{
    public function __construct(private readonly ManageOrganizations $manage) {}

    public function submit(User $user, string $name, string $subdomain, ?string $city): OrganizationRequest
    {
        $subdomain = Subdomain::normalize($subdomain);
        $problem = Subdomain::problem($subdomain)
            ?? (OrganizationRequest::query()->where('status', OrganizationRequest::PENDING)->where('subdomain', $subdomain)->where('user_id', '!=', $user->id)->exists()
                ? 'Este endereço já foi pedido por outra barbearia.' : null);
        if ($problem !== null) {
            throw new BusinessRuleException('invalid_subdomain', $problem, 422, ['subdomain' => [$problem]]);
        }

        $request = Tenancy::centralDb()->transaction(function () use ($user, $name, $subdomain, $city) {
            if (OrganizationRequest::query()->where('user_id', $user->id)->where('status', OrganizationRequest::PENDING)->lockForUpdate()->exists()) {
                throw new BusinessRuleException('request_pending', 'Você já tem um pedido em análise. Aguarde a resposta ou cancele o pedido.', 409);
            }
            $request = OrganizationRequest::create(['user_id' => $user->id, 'name' => trim($name), 'subdomain' => $subdomain, 'city' => $city === null || trim($city) === '' ? null : trim($city)]);
            PlatformAdmin::audit($user, 'platform.organization_requested', null, ['request_id' => $request->id, 'name' => $request->name, 'subdomain' => $subdomain]);

            return $request;
        });

        Mail::to($user->email)->send(new OrganizationRequestMail(OrganizationRequestMail::RECEIVED, $this->first($user), $request->name));
        $admins = User::query()->whereIn('id', Tenancy::centralDb()->table('platform_admins')->pluck('user_id'))->where('status', User::STATUS_ACTIVE)->get();
        foreach ($admins as $admin) {
            Mail::to($admin->email)->send(new PlatformNoticeMail($request->name, Links::app('/vixforge')));
        }

        return $request;
    }

    public function cancel(User $user, string $id): OrganizationRequest
    {
        return Tenancy::centralDb()->transaction(function () use ($user, $id) {
            $request = $this->lockPending(OrganizationRequest::query()->where('user_id', $user->id), $id);
            $request->forceFill(['status' => OrganizationRequest::CANCELLED, 'decided_at' => now()])->save();

            return $request;
        });
    }

    /**
     * B4: o pedido é reservado (aprovado) antes de criar a barbearia, para dois cliques não criarem duas;
     * a criação fica fora dessa transação porque agenda o job que cria o banco. Se falhar, volta a "em análise".
     */
    public function approve(User $admin, string $id, ?string $subdomain): OrganizationRequest
    {
        $request = Tenancy::centralDb()->transaction(function () use ($admin, $id) {
            $request = $this->lockPending(OrganizationRequest::query()->with('user'), $id);
            if (! $request->user->isActive()) {
                throw new BusinessRuleException('account_unavailable', 'A conta de quem pediu não está ativa.', 409);
            }
            $request->forceFill(['status' => OrganizationRequest::APPROVED, 'decided_by' => $admin->id, 'decided_at' => now()])->save();

            return $request;
        });

        try {
            $result = $this->manage->create($admin, $request->name, $request->user->name, $request->user->email, $subdomain ?? $request->subdomain);
        } catch (\Throwable $e) {
            $request->forceFill(['status' => OrganizationRequest::PENDING, 'decided_by' => null, 'decided_at' => null])->save();
            throw $e;
        }
        $org = $result['organization'];
        $request->forceFill(['organization_id' => $org->id, 'subdomain' => $org->subdomain ?? $request->subdomain])->save();
        PlatformAdmin::audit($admin, 'platform.organization_request_approved', $org->id, ['request_id' => $request->id]);
        Mail::to($request->user->email)->send(new OrganizationRequestMail(OrganizationRequestMail::APPROVED, $this->first($request->user), $request->name, Links::site($org, '/entrar')));

        return $request;
    }

    public function reject(User $admin, string $id, string $reason): OrganizationRequest
    {
        $request = Tenancy::centralDb()->transaction(function () use ($admin, $id, $reason) {
            $request = $this->lockPending(OrganizationRequest::query()->with('user'), $id);
            $request->forceFill(['status' => OrganizationRequest::REJECTED, 'reason' => $reason, 'decided_by' => $admin->id, 'decided_at' => now()])->save();
            PlatformAdmin::audit($admin, 'platform.organization_request_rejected', null, ['request_id' => $request->id, 'motivo' => $reason]);

            return $request;
        });
        Mail::to($request->user->email)->send(new OrganizationRequestMail(OrganizationRequestMail::REJECTED, $this->first($request->user), $request->name, reason: $reason));

        return $request;
    }

    /** @param  Builder<OrganizationRequest>  $query */
    private function lockPending($query, string $id): OrganizationRequest
    {
        $request = $query->whereKey($id)->lockForUpdate()->first()
            ?? throw new BusinessRuleException('request_not_found', 'Pedido não encontrado.', 404);
        if ($request->status !== OrganizationRequest::PENDING) {
            throw new BusinessRuleException('request_closed', 'Este pedido já foi respondido.', 409);
        }

        return $request;
    }

    private function first(User $user): string
    {
        return explode(' ', $user->name)[0];
    }
}
