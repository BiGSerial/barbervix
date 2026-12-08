<?php

namespace App\Support;

use App\Events\UnitChanged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Avisa os aparelhos da unidade que algo mudou (regras T6 e T7 da 1.5).
 * Só depois do commit, e uma falha no envio nunca desfaz nem quebra a operação.
 */
final class Realtime
{
    /** @param  'queue'|'agenda'  $scope */
    public static function changed(string $unitId, string $scope): void
    {
        DB::afterCommit(function () use ($unitId, $scope) {
            try {
                event(new UnitChanged($unitId, $scope));
            } catch (Throwable $e) {
                Log::warning('realtime_broadcast_failed', ['unit_id' => $unitId, 'scope' => $scope, 'error' => $e::class]);
            }
        });
    }
}
