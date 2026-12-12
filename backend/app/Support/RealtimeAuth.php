<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;

/**
 * Assinatura de canal privado no protocolo do Reverb/Pusher (regra T8 da 1.5).
 * Quem chama já conferiu se a pessoa ou a TV pode ouvir aquele canal.
 */
final class RealtimeAuth
{
    /** Configuração pública para o cliente se conectar (sem segredo); null = tempo real desligado. */
    /** @return array{key: string, host: string, port: int, scheme: string}|null */
    public static function clientConfig(): ?array
    {
        if (config('broadcasting.default') !== 'reverb' || ! config('broadcasting.connections.reverb.key')) {
            return null;
        }
        // The browser uses the public WebSocket endpoint. Server-side broadcasts use
        // the internal Compose endpoint configured in broadcasting.connections.reverb.options.
        $options = (array) config('reverb.apps.apps.0.options', []);

        return [
            'key' => (string) config('broadcasting.connections.reverb.key'),
            'host' => (string) ($options['host'] ?? 'localhost'),
            'port' => (int) ($options['port'] ?? 443),
            'scheme' => (string) ($options['scheme'] ?? 'https'),
        ];
    }

    /** @return array{auth: string} */
    public static function sign(string $socketId, string $channel): array
    {
        if (! preg_match('/^\d+\.\d+$/', $socketId)) {
            throw new BusinessRuleException('invalid_socket', 'Conexão em tempo real inválida.', 422);
        }
        $key = (string) config('broadcasting.connections.reverb.key');
        $secret = (string) config('broadcasting.connections.reverb.secret');
        if ($key === '' || $secret === '') {
            throw new BusinessRuleException('realtime_disabled', 'Tempo real desligado neste servidor.', 409);
        }

        return ['auth' => $key.':'.hash_hmac('sha256', $socketId.':'.$channel, $secret)];
    }

    /** Extrai o id da unidade de "private-{prefixo}.{uuid}". */
    public static function unitFrom(string $channel, string $prefix): ?string
    {
        return preg_match('/^private-'.preg_quote($prefix, '/').'\.([0-9a-f-]{36})$/', $channel, $m) === 1 ? $m[1] : null;
    }
}
