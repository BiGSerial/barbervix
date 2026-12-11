<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Accounts\OrganizationRequests;
use App\Http\Controllers\Controller;
use App\Models\OrganizationRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Painel Vixforge: pedidos de cadastro de barbearia (1.37, B3–B5). */
final class PlatformRequestController extends Controller
{
    public function index(): JsonResponse
    {
        $rows = OrganizationRequest::query()->with('user')->where('status', OrganizationRequest::PENDING)->orderBy('created_at')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn (OrganizationRequest $r) => [
            'id' => $r->id, 'name' => $r->name, 'subdomain' => $r->subdomain, 'address' => $r->subdomain.'.'.config('tenancy.domain'),
            'city' => $r->city, 'owner_name' => $r->user->name, 'owner_email' => $r->user->email,
            'created_at' => $r->created_at->toIso8601String(), 'allowed_actions' => ['approve', 'reject'],
        ])->values()]);
    }

    public function approve(Request $request, string $organizationRequest, OrganizationRequests $requests): JsonResponse
    {
        $data = $request->validate(['subdomain' => ['nullable', 'string', 'max:40']]);
        $result = $requests->approve($this->actor($request), $organizationRequest, $data['subdomain'] ?? null);

        return response()->json(['data' => ['organization_id' => $result->organization_id]]);
    }

    public function reject(Request $request, string $organizationRequest, OrganizationRequests $requests): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);
        $requests->reject($this->actor($request), $organizationRequest, trim($data['reason']));

        return response()->json(['data' => ['ok' => true]]);
    }

    private function actor(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
