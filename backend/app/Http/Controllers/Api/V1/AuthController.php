<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Auth\ChangePassword;
use App\Actions\Auth\Login;
use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ChangePasswordRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

final class AuthController extends Controller
{
    public function login(Request $request, Login $login): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'max:254'],
            'password' => ['required', 'string', 'max:200'],
        ]);

        if (! $request->hasSession()) {
            // Login por sessão é só para a SPA (origem confiável). Apps nativos terão fluxo de token próprio.
            throw new BusinessRuleException('stateful_origin_required', 'Origem não autorizada para login por sessão.', 400);
        }

        $user = $login($data['email'], $data['password']);

        return response()->json(['data' => ['must_change_password' => $user->must_change_password]]);
    }

    public function logout(Request $request, AuditLogger $audit): Response
    {
        $user = $request->user();
        $audit->record('auth.logout', $user, actorUserId: $user?->getAuthIdentifier());

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function changePassword(ChangePasswordRequest $request, ChangePassword $change): Response
    {
        $change($request->user(), $request->string('current_password'), $request->string('password'));

        return response()->noContent();
    }
}
