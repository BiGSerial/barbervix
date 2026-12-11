<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Accounts\AccountSignup;
use App\Actions\Accounts\JoinRequests;
use App\Actions\Accounts\PasswordReset;
use App\Actions\Sites\PublicSite;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Support\Tenancy\HostScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

/** Conta própria e nova senha (1.37): respostas iguais para qualquer e-mail. */
final class AccountController extends Controller
{
    public function signup(Request $request, AccountSignup $signup, PublicSite $site): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'max:200', Password::min(10)->letters()->numbers()],
            'site' => [HostScope::enforced() ? 'nullable' : 'required', 'string', 'max:40'],
            'accept_terms' => ['accepted'],
        ], ['accept_terms.accepted' => 'Para criar a conta, aceite o uso dos seus dados descrito abaixo.']);
        // A1: conta de profissional nasce na página de uma barbearia; no endereço do BarberVix não há cadastro
        $org = HostScope::enforced() ? HostScope::requireTenant() : $site->find((string) $data['site']);
        if ($org === null || ! $org->isActive()) {
            throw new BusinessRuleException('site_not_found', 'Barbearia não encontrada.', 404);
        }
        $signup->request($org, $data['name'], $data['email'], $data['password']);

        return response()->json(['data' => ['message' => 'Enviamos um link para o seu e-mail. Abra para concluir o cadastro.']], 202);
    }

    public function confirm(Request $request, AccountSignup $signup, JoinRequests $joins): JsonResponse
    {
        $this->sessionRequired($request);
        $data = $request->validate(['token' => ['required', 'string', 'max:100']]);
        $result = $signup->confirm($data['token'], $joins);

        return response()->json(['data' => ['join_requested' => $result['join_requested']]]);
    }

    public function forgot(Request $request, PasswordReset $reset): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:254']]);
        $reset->request($data['email'], HostScope::enforced() ? HostScope::organization() : null);

        return response()->json(['data' => ['message' => 'Se este e-mail tiver conta, enviamos um link para criar uma nova senha.']], 202);
    }

    public function reset(Request $request, PasswordReset $reset): JsonResponse
    {
        $this->sessionRequired($request);
        $data = $request->validate([
            'token' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string', 'max:200', Password::min(10)->letters()->numbers()],
        ]);
        $result = $reset->reset($data['token'], $data['password']);

        return response()->json(['data' => ['ok' => true, 'signed_in' => $result['signed_in']]]);
    }

    private function sessionRequired(Request $request): void
    {
        if (! $request->hasSession()) {
            throw new BusinessRuleException('stateful_origin_required', 'Origem não autorizada para login por sessão.', 400);
        }
    }
}
