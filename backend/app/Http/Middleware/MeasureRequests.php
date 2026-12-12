<?php

namespace App\Http\Middleware;

use App\Domain\Monitoring\RequestMeter;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 1.40 (M5): mede cada requisição da API (tempo e situação); a própria tela de monitoramento não conta. */
final class MeasureRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $start = hrtime(true);
        $status = 500;
        try {
            $response = $next($request);
            $status = $response->getStatusCode();

            return $response;
        } finally {
            if (! $request->is('api/v1/platform/monitoring')) {
                $org = $request->attributes->get('metered_organization_id');
                RequestMeter::record((hrtime(true) - $start) / 1e6, $status, is_string($org) ? $org : null);
            }
        }
    }
}
