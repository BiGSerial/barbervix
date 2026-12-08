<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Members\RespondInvitation;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterByInvitationRequest;
use App\Models\MemberInvitation;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Convite aberto pelo link do e-mail (C9–C17). O link é a credencial: quem o tem
 * recebeu o e-mail. Aceitar com conta existente exige login (InvitationResponseController).
 */
final class PublicInvitationController extends Controller
{
    public function __construct(
        private readonly RespondInvitation $respond,
        private readonly TenantContext $context,
    ) {}

    public function show(Request $request, string $token): JsonResponse
    {
        $invitation = $this->respond->findByToken($token);
        $user = $request->user('sanctum');

        return response()->json(['data' => $this->describe($invitation, $user instanceof User ? $user : null)]);
    }

    public function register(RegisterByInvitationRequest $request, string $token): JsonResponse
    {
        if (! $request->hasSession()) {
            // Cria a conta e já entra: só pela SPA (origem confiável), como o login.
            throw new BusinessRuleException('stateful_origin_required', 'Origem não autorizada para login por sessão.', 400);
        }
        $invitation = $this->respond->findByToken($token);
        $membership = $this->respond->registerAndAccept(
            $invitation,
            $request->string('name')->trim()->toString(),
            $request->string('password')->toString(),
        );

        return response()->json(['data' => ['organization_id' => $membership->organization_id]], 201);
    }

    public function decline(string $token): JsonResponse
    {
        $invitation = $this->respond->decline($this->respond->findByToken($token));

        return response()->json(['data' => ['status' => $invitation->status]]);
    }

    /** @return array<string, mixed> */
    private function describe(MemberInvitation $invitation, ?User $user): array
    {
        $organization = $this->context->organization();
        $accountExists = $this->context->withoutTenancy(
            fn () => User::query()->where('email_hash', $invitation->email_hash)->exists(),
        );

        return [
            'organization' => [
                'id' => $organization->id,
                'name' => $organization->publicName(),
                'branding' => $organization->branding(),
            ],
            'role' => ['name' => $invitation->role->name],
            'name' => $invitation->name,
            'email_masked' => $invitation->maskedEmail(),
            'status' => $invitation->effectiveStatus(),
            'expires_at' => $invitation->expires_at->toIso8601String(),
            // C10: só quem tem o link (chegou ao e-mail) fica sabendo.
            'account_exists' => $accountExists,
            // Se há alguém logado, se é a conta do convite (para a tela oferecer "Aceitar" ou "Trocar de conta").
            'signed_in_as_invitee' => $user ? $user->email_hash === $invitation->email_hash : null,
        ];
    }
}
