<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Accounts\JoinRequests;
use App\Actions\Accounts\OrganizationRequests;
use App\Http\Controllers\Controller;
use App\Models\JoinRequest;
use App\Models\OrganizationRequest;
use App\Models\User;
use App\Support\Tenancy\Subdomain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Pedidos da própria pessoa (1.37): entrar numa equipe e cadastrar barbearia. */
final class MyRequestsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => self::summary($this->user($request))]);
    }

    /** @return array{join_requests: list<array<string, mixed>>, organization_requests: list<array<string, mixed>>, domain: string} */
    public static function summary(User $user): array
    {
        $joins = JoinRequest::query()->with('organization')->where('user_id', $user->id)
            ->where(fn ($q) => $q->where('status', JoinRequest::PENDING)->orWhere('updated_at', '>', now()->subDays(30)))
            ->whereIn('status', [JoinRequest::PENDING, JoinRequest::REJECTED])->orderByDesc('created_at')->limit(20)->get();
        $orgs = OrganizationRequest::query()->where('user_id', $user->id)
            ->where(fn ($q) => $q->where('status', OrganizationRequest::PENDING)->orWhere('updated_at', '>', now()->subDays(30)))
            ->whereIn('status', [OrganizationRequest::PENDING, OrganizationRequest::REJECTED])->orderByDesc('created_at')->limit(5)->get();

        return [
            'join_requests' => array_values($joins->map(fn (JoinRequest $j) => self::joinRow($j))->all()),
            'organization_requests' => array_values($orgs->map(fn (OrganizationRequest $o) => [
                'id' => $o->id, 'name' => $o->name, 'address' => $o->subdomain.'.'.config('tenancy.domain'), 'city' => $o->city,
                'status' => $o->status, 'status_label' => $o->statusLabel(), 'reason' => $o->reason,
                'created_at' => $o->created_at->toIso8601String(),
                'allowed_actions' => $o->status === OrganizationRequest::PENDING ? ['cancel'] : [],
            ])->all()),
            'domain' => (string) config('tenancy.domain'),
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
        $data = $request->validate(['address' => ['required', 'string', 'max:120'], 'message' => ['nullable', 'string', 'max:200']]);
        $joins->submit($this->user($request), $data['address'], $data['message'] ?? null);

        return response()->json(['data' => self::summary($this->user($request))], 201);
    }

    public function cancelJoin(Request $request, string $joinRequest, JoinRequests $joins): JsonResponse
    {
        $joins->cancel($this->user($request), $joinRequest);

        return response()->json(['data' => self::summary($this->user($request))]);
    }

    public function organization(Request $request, OrganizationRequests $requests): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'subdomain' => ['required', 'string', 'max:40'],
            'city' => ['nullable', 'string', 'max:80'],
        ]);
        $requests->submit($this->user($request), $data['name'], $data['subdomain'], $data['city'] ?? null);

        return response()->json(['data' => self::summary($this->user($request))], 201);
    }

    public function cancelOrganization(Request $request, string $organizationRequest, OrganizationRequests $requests): JsonResponse
    {
        $requests->cancel($this->user($request), $organizationRequest);

        return response()->json(['data' => self::summary($this->user($request))]);
    }

    /** Endereço livre? Para o formulário avisar enquanto digita (quem decide é o pedido). */
    public function checkSubdomain(Request $request): JsonResponse
    {
        $data = $request->validate(['subdomain' => ['required', 'string', 'max:40']]);
        $problem = Subdomain::problem($data['subdomain']);

        return response()->json(['data' => ['available' => $problem === null, 'message' => $problem,
            'address' => Subdomain::normalize($data['subdomain']).'.'.config('tenancy.domain')]]);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
