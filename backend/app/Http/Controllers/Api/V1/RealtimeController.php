<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permission;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Support\RealtimeAuth;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Tempo real da equipe: configuração e autorização do canal da unidade (T8). */
final class RealtimeController extends Controller
{
    public function config(): JsonResponse
    {
        return response()->json(['data' => RealtimeAuth::clientConfig()]);
    }

    public function auth(Request $request, TenantContext $context): JsonResponse
    {
        $data = $request->validate(['socket_id' => ['required', 'string', 'max:40'], 'channel_name' => ['required', 'string', 'max:120']]);
        $unitId = RealtimeAuth::unitFrom($data['channel_name'], 'queue');
        $unit = $unitId ? $context->accessibleUnit($unitId) : null;
        if ($unit === null || ! ($context->can(Permission::QueueView) || $context->can(Permission::AgendaOwn))) {
            throw new BusinessRuleException('forbidden', 'Você não tem permissão para esta ação.', 403);
        }

        return response()->json(RealtimeAuth::sign($data['socket_id'], $data['channel_name']));
    }
}
