<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Accounts\AccountSignup;
use App\Actions\Accounts\PasswordReset;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/** Conta própria e nova senha (1.37): respostas iguais para qualquer e-mail. */
final class AccountController extends Controller
{
    public function signup(Request $request, AccountSignup $signup): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'max:200', Password::min(10)->letters()->numbers()],
            'intent' => ['required', Rule::in(AccountSignup::INTENTS)],
            'site' => ['nullable', 'string', 'max:40'],
            'accept_terms' => ['accepted'],
        ], ['accept_terms.accepted' => 'Para criar a conta, aceite o uso dos seus dados descrito abaixo.']);
        $signup->request($data['name'], $data['email'], $data['password'], $data['intent'], $data['site'] ?? null);

        return response()->json(['data' => ['message' => 'Enviamos um link para o seu e-mail. Abra para concluir o cadastro.']], 202);
    }

    public function confirm(Request $request, AccountSignup $signup): JsonResponse
    {
        $this->sessionRequired($request);
        $data = $request->validate(['token' => ['required', 'string', 'max:100']]);
        $result = $signup->confirm($data['token']);

        return response()->json(['data' => ['intent' => $result['intent'], 'site' => $result['site']]]);
    }

    public function forgot(Request $request, PasswordReset $reset): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:254']]);
        $reset->request($data['email']);

        return response()->json(['data' => ['message' => 'Se este e-mail tiver conta, enviamos um link para criar uma nova senha.']], 202);
    }

    public function reset(Request $request, PasswordReset $reset): JsonResponse
    {
        $this->sessionRequired($request);
        $data = $request->validate([
            'token' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string', 'max:200', Password::min(10)->letters()->numbers()],
        ]);
        $reset->reset($data['token'], $data['password']);

        return response()->json(['data' => ['ok' => true]]);
    }

    private function sessionRequired(Request $request): void
    {
        if (! $request->hasSession()) {
            throw new BusinessRuleException('stateful_origin_required', 'Origem não autorizada para login por sessão.', 400);
        }
    }
}
