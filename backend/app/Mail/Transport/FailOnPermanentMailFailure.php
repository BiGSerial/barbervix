<?php

namespace App\Mail\Transport;

use Closure;

/**
 * Middleware da fila para e-mails: recusa definitiva do provedor (KingHostPermanentFailure) marca o
 * envio como falho na hora, sem nova tentativa (reenviar pode duplicar o e-mail). Sem closure, para
 * o job continuar serializável.
 */
final class FailOnPermanentMailFailure
{
    public function handle(mixed $job, Closure $next): mixed
    {
        try {
            return $next($job);
        } catch (KingHostPermanentFailure $e) {
            $job->fail($e);

            throw $e;
        }
    }
}
