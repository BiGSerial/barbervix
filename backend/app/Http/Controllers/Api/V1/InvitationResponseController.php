<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Members\RespondInvitation;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Aceitar ou recusar logado: pelo link (C11) ou pela lista em "Escolher barbearia" (C18). */
final class InvitationResponseController extends Controller
{
    public function __construct(private readonly RespondInvitation $respond) {}

    public function acceptByToken(Request $request, string $token): JsonResponse
    {
        $membership = $this->respond->acceptAsUser($this->respond->findByToken($token), $this->user($request));

        return response()->json(['data' => ['organization_id' => $membership->organization_id]]);
    }

    public function accept(Request $request, string $invitation): JsonResponse
    {
        $user = $this->user($request);
        $membership = $this->respond->inInvitingOrganization($user, $invitation,
            fn () => $this->respond->acceptAsUser($this->respond->findForUser($user, $invitation), $user));

        return response()->json(['data' => ['organization_id' => $membership->organization_id]]);
    }

    public function decline(Request $request, string $invitation): JsonResponse
    {
        $user = $this->user($request);
        $declined = $this->respond->inInvitingOrganization($user, $invitation,
            fn () => $this->respond->decline($this->respond->findForUser($user, $invitation), $user));

        return response()->json(['data' => ['status' => $declined->status]]);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
