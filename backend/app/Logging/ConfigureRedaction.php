<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Logger as Monolog;

/** "tap" dos canais de log: aplica RedactPersonalData a todos os handlers. */
final class ConfigureRedaction
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        if ($monolog instanceof Monolog) {
            $monolog->pushProcessor(new RedactPersonalData);
        }
    }
}
