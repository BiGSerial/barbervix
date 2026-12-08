<?php

namespace App\Http\Middleware;

use App\Exceptions\BusinessRuleException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Senha provisória (definida por um gestor) precisa ser trocada antes de qualquer operação. */
final class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password) {
            throw new BusinessRuleException('password_change_required', 'Troque a senha provisória para continuar.', 403);
        }

        return $next($request);
    }
}
