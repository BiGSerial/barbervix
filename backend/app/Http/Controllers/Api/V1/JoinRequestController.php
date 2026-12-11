<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Accounts\JoinRequests;
use App\Domain\Access\Permission;
use App\Http\Controllers\Controller;
use App\Models\JoinRequest;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Pedidos para entrar na equipe, do lado da barbearia (1.37, J4–J6). */
final class JoinRequestController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function index(): JsonResponse
    {
        $this->authorizePermission(Permission::MembersManage);
        $rows = JoinRequest::query()->with('user')->where('organization_id', $this->context->organizationId())
            ->where('status', JoinRequest::PENDING)->orderBy('created_at')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn (JoinRequest $j) => [
            'id' => $j->id,
            'name' => $j->user->name,
            'email' => $j->user->email,
            'message' => $j->message,
            'created_at' => $j->created_at->toIso8601String(),
            'allowed_actions' => ['accept', 'reject'],
        ])->values()]);
    }

    public function accept(Request $request, string $joinRequest, JoinRequests $joins): JsonResponse
    {
        $this->authorizePermission(Permission::MembersManage);
        $data = $request->validate([
            'role_id' => ['required', 'uuid'],
            'all_units' => ['required', 'boolean'],
            'unit_ids' => ['array', 'max:200'],
            'unit_ids.*' => ['uuid'],
            'professional_name' => ['nullable', 'string', 'min:2', 'max:60'],
        ]);
        /** @var list<string> $units */
        $units = array_values($data['unit_ids'] ?? []);
        $joins->accept($this->context->membership(), $joinRequest, $data['role_id'], (bool) $data['all_units'], $units, $data['professional_name'] ?? null);

        return response()->json(['data' => ['ok' => true]]);
    }

    public function reject(string $joinRequest, JoinRequests $joins): JsonResponse
    {
        $this->authorizePermission(Permission::MembersManage);
        $joins->reject($this->context->membership(), $joinRequest);

        return response()->json(['data' => ['ok' => true]]);
    }
}
