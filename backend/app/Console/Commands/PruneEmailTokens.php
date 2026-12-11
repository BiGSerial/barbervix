<?php

namespace App\Console\Commands;

use App\Models\ClientSession;
use App\Models\EmailToken;
use Illuminate\Console\Command;

/**
 * Retenção (1.37, LGPD): fichas de e-mail vencidas ou usadas e sessões do cliente encerradas somem
 * em 7 dias. Cadastro não confirmado não vira dado guardado.
 */
final class PruneEmailTokens extends Command
{
    protected $signature = 'barbervix:prune-email-tokens';

    protected $description = 'Apaga fichas de e-mail e sessões de cliente vencidas';

    public function handle(): int
    {
        $limit = now()->subDays(7);
        $tokens = EmailToken::query()->where(fn ($q) => $q->where('expires_at', '<', $limit)->orWhere('used_at', '<', $limit))->delete();
        $sessions = ClientSession::query()->where(fn ($q) => $q->where('expires_at', '<', $limit)->orWhere('revoked_at', '<', $limit))->delete();
        // Ficha vencida e não usada: o que a pessoa digitou some já, sem esperar os 7 dias.
        EmailToken::query()->whereNull('used_at')->where('expires_at', '<', now())->whereNotNull('payload')->update(['payload' => null]);
        $this->info("Fichas apagadas: {$tokens}. Sessões apagadas: {$sessions}.");

        return self::SUCCESS;
    }
}
