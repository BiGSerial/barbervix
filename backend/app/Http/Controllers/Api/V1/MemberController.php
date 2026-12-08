<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Members\SaveMember;
use App\Domain\Access\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\MemberRequest;
use App\Http\Resources\MemberResource;
use App\Models\Membership;
use App\Support\Security\BlindIndex;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class MemberController extends Controller
{
    public function index(Request $request, TenantContext $context): AnonymousResourceCollection
    {
        $this->authorizePermission(Permission::MembersView);
        $canManage = $context->can(Permission::MembersManage);
        $request->validate(['q' => ['nullable', 'string', 'max:120']]);
        $search = $request->string('q')->trim()->value();

        $members = Membership::query()
            ->with(['role', 'units', 'user'])
            ->join('users', 'users.id', '=', 'memberships.user_id')
            ->when($search !== '', function ($query) use ($search, $canManage) {
                // Busca por nome; por e-mail só quem pode ver e-mails, e só exata (e-mail é cifrado).
                $query->where(function ($q) use ($search, $canManage) {
                    $q->where('users.name', 'ilike', '%'.addcslashes($search, '%_\\').'%');
                    if ($canManage && str_contains($search, '@')) {
                        $q->orWhere('users.email_hash', app(BlindIndex::class)->email($search));
                    }
                });
            })
            ->orderBy('users.name')
            ->select('memberships.*')
            ->paginate(50);

        return MemberResource::collection($members)->additional(['meta' => [
            'allowed_actions' => $canManage ? ['create'] : [],
            // Quem tem acesso restrito só concede as unidades que acessa (regra em SaveMember).
            'can_grant_all_units' => $canManage && $context->membership()->all_units,
        ]]);
    }

    public function show(string $member): MemberResource
    {
        $this->authorizePermission(Permission::MembersView);

        return new MemberResource($this->find($member));
    }

    public function store(MemberRequest $request, SaveMember $save): JsonResponse
    {
        $this->authorizePermission(Permission::MembersManage);
        $result = $save->create($request->forCreate());

        return (new MemberResource($result['membership']))
            ->additional(['meta' => [
                // Exibida uma única vez; não é recuperável depois.
                'temporary_password' => $result['temporary_password'],
                'existing_user' => $result['temporary_password'] === null,
            ]])
            ->response()->setStatusCode(201);
    }

    public function update(MemberRequest $request, string $member, SaveMember $save): MemberResource
    {
        $this->authorizePermission(Permission::MembersManage);

        return new MemberResource($save->update($this->find($member), $request->forUpdate()));
    }

    private function find(string $id): Membership
    {
        return Membership::query()->with(['role', 'units', 'user'])->find($id) ?? throw new NotFoundHttpException;
    }
}
