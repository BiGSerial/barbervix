<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Sites\ClientArea;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\ClientSession;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/** Área do cliente (1.37, M3–M8): a sessão vem do cookie HttpOnly; sem ela, 401. */
final class ClientAreaController extends Controller
{
    public function __construct(private readonly ClientArea $area) {}

    public function me(Request $request): JsonResponse
    {
        [$session, $org] = $this->session($request);

        return response()->json(['data' => $this->area->me($org, $session)]);
    }

    public function update(Request $request): JsonResponse
    {
        [$session, $org] = $this->session($request);
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:120'], 'phone' => ['nullable', 'string', 'max:30']]);
        $this->area->update($org, $session, $data['name'], $data['phone'] ?? null);

        return response()->json(['data' => $this->area->me($org, $session)]);
    }

    public function deletion(Request $request): JsonResponse
    {
        [$session, $org] = $this->session($request);
        $this->area->requestDeletion($org, $session);

        return response()->json(['data' => ['ok' => true]])->withCookie(Cookie::forget(ClientSession::COOKIE, '/api/v1/client'));
    }

    public function logout(Request $request): JsonResponse
    {
        $session = $this->area->resolve(self::token($request));
        if ($session !== null) {
            $this->area->close($session);
        }

        return response()->json(['data' => ['ok' => true]])->withCookie(Cookie::forget(ClientSession::COOKIE, '/api/v1/client'));
    }

    private static function token(Request $request): ?string
    {
        $value = $request->cookie(ClientSession::COOKIE);

        return is_string($value) ? $value : null;
    }

    /** @return array{0: ClientSession, 1: Organization} */
    private function session(Request $request): array
    {
        $session = $this->area->resolve(self::token($request));
        $org = $session === null ? null : $this->area->organizationOf($session);
        if ($session === null || $org === null) {
            throw new BusinessRuleException('client_session_required', 'Entre de novo com o link enviado ao seu e-mail.', 401);
        }

        return [$session, $org];
    }
}
