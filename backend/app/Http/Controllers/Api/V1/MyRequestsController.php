<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Accounts\JoinRequests;
use App\Http\Controllers\Controller;
use App\Models\JoinRequest;
use App\Models\User;
use App\Support\Tenancy\HostScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pedidos da própria pessoa para entrar numa equipe (1.37). No endereço de uma barbearia, só os
 * pedidos dela aparecem e o pedido vai para ela (H6); o endereço digitado vale só sem a regra.
 */
final class MyRequestsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => self::summary($this->user($request))]);
    }

    /** @return array{join_requests: list<array<string, mixed>>, can_request: bool} */
    public static function summary(User $user): array
    {
        $host = HostScope::enforced() ? HostScope::organization() : null;
        $joins = JoinRequest::query()->with('organization')->where('user_id', $user->id)
            ->when(HostScope::enforced(), fn ($q) => $q->where('organization_id', $host?->id))
            ->where(fn ($q) => $q->where('status', JoinRequest::PENDING)->orWhere('updated_at', '>', now()->subDays(30)))
            ->whereIn('status', [JoinRequest::PENDING, JoinRequest::REJECTED])->orderByDesc('created_at')->limit(20)->get();

        return [
            'join_requests' => array_values($joins->map(fn (JoinRequest $j) => self::joinRow($j))->all()),
            // pode pedir daqui? só num endereço de barbearia (ou em qualquer um, sem a regra)
            'can_request' => ! HostScope::enforced() || $host !== null,
        ];
    }

    /** @return array<string, mixed> */
    private static function joinRow(JoinRequest $j): array
    {
        return [
            'id' => $j->id, 'organization' => ['name' => $j->organization->publicName(), 'logo_url' => null],
            'status' => $j->status, 'status_label' => $j->statusLabel(), 'created_at' => $j->created_at->toIso8601String(),
            'allowed_actions' => $j->status === JoinRequest::PENDING ? ['cancel'] : [],
        ];
    }

    public function join(Request $request, JoinRequests $joins): JsonResponse
    {
        $data = $request->validate(['address' => [HostScope::enforced() ? 'nullable' : 'required', 'string', 'max:120'], 'message' => ['nullable', 'string', 'max:200']]);
        $address = HostScope::enforced() ? (string) HostScope::requireTenant()?->subdomain : (string) $data['address'];
        $joins->submit($this->user($request), $address, $data['message'] ?? null);

        return response()->json(['data' => self::summary($this->user($request))], 201);
    }

    public function cancelJoin(Request $request, string $joinRequest, JoinRequests $joins): JsonResponse
    {
        $joins->cancel($this->user($request), $joinRequest);

        return response()->json(['data' => self::summary($this->user($request))]);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
