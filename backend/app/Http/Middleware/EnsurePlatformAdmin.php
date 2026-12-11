<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Platform\PlatformAdmin;
use App\Support\Tenancy\HostScope;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Painel Vixforge (S3): quem não é administrador da plataforma recebe 404, sem saber que existe. */
final class EnsurePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! PlatformAdmin::is($user) || ! HostScope::allowsPlatform()) { // H4
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
