<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Demo\RestoreDemo;
use App\Domain\Access\SystemRole;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/** S4, D2: o proprietário da barbearia de demonstração a restaura, com a senha confirmada. */
final class DemoController extends Controller
{
    public function restore(Request $request, TenantContext $context, RestoreDemo $restore): JsonResponse
    {
        $org = $context->organization();
        if (! $org->demo) {
            throw new BusinessRuleException('not_demo', 'Esta barbearia não é de demonstração.', 404);
        }
        if ($context->membership()->role->key !== SystemRole::Owner->value) {
            throw new BusinessRuleException('forbidden', 'Só o proprietário restaura a demonstração.', 403);
        }
        $data = $request->validate(['password' => ['required', 'string', 'max:200']]);
        /** @var User $user */
        $user = $request->user();
        $key = 'demo-restore-password:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new BusinessRuleException('too_many_attempts', 'Muitas tentativas de senha. Tente de novo em alguns minutos.', 429);
        }
        if (! Hash::check($data['password'], (string) $user->getAuthPassword())) {
            RateLimiter::hit($key, 900);
            throw new BusinessRuleException('invalid_password', 'Senha incorreta.', 422, ['password' => ['Senha incorreta.']]);
        }
        RateLimiter::clear($key);
        $context->clear(); // o vínculo atual deixa de existir durante a restauração
        $restored = $restore($org, $user);

        return response()->json(['data' => ['restored_at' => $restored->demo_restored_at?->toIso8601String()]]);
    }
}
