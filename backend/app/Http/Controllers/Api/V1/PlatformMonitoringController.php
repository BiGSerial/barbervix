<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Monitoring\SystemMonitor;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** 1.40: monitoramento do sistema no Painel BarberVix (a tela consulta de poucos em poucos segundos). */
final class PlatformMonitoringController extends Controller
{
    public function __invoke(Request $request, SystemMonitor $monitor): JsonResponse
    {
        $data = $request->validate(['window' => ['nullable', Rule::in(array_keys(SystemMonitor::WINDOWS))]]);

        return response()->json(['data' => $monitor->snapshot($data['window'] ?? '24h')]);
    }
}
