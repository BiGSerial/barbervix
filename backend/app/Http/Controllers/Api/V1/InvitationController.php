<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Members\InviteMember;
use App\Domain\Access\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\InvitationRequest;
use App\Http\Resources\InvitationResource;
use App\Models\MemberInvitation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Convites da equipe, do lado da barbearia (1.1c, C1–C8). */
final class InvitationController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $this->authorizePermission(Permission::MembersManage);

        $invitations = MemberInvitation::query()
            ->with(['role', 'units'])
            ->whereIn('status', [MemberInvitation::PENDING, MemberInvitation::EXPIRED])
            ->orderBy('name')
            ->limit(200)
            ->get();

        return InvitationResource::collection($invitations);
    }

    public function store(InvitationRequest $request, InviteMember $invite): JsonResponse
    {
        $this->authorizePermission(Permission::MembersManage);

        return (new InvitationResource($invite->create($request->forCreate())))->response()->setStatusCode(201);
    }

    public function resend(string $invitation, InviteMember $invite): InvitationResource
    {
        $this->authorizePermission(Permission::MembersManage);

        return new InvitationResource($invite->resend($this->find($invitation)));
    }

    public function revoke(string $invitation, InviteMember $invite): InvitationResource
    {
        $this->authorizePermission(Permission::MembersManage);

        return new InvitationResource($invite->revoke($this->find($invitation)));
    }

    private function find(string $id): MemberInvitation
    {
        return MemberInvitation::query()->with(['role', 'units'])->find($id) ?? throw new NotFoundHttpException;
    }
}
