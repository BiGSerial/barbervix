<?php

use App\Domain\Offline\EcdsaSignature;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Aparelho de contingência simulado: chave EC P-256 e diário encadeado, como o navegador faz. */
final class FakeOfflineDevice
{
    public int $seq = 0;

    public string $prev;

    public string $spki;

    public ?string $grant = null;

    private OpenSSLAsymmetricKey $key;

    public function __construct()
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        assert($key !== false);
        $this->key = $key;
        $details = openssl_pkey_get_details($key);
        assert($details !== false);
        $this->spki = trim(str_replace(['-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----', "\n"], '', $details['key']));
        $this->prev = str_repeat('0', 64);
    }

    /** @return array{body: string, hash: string, signature: string} */
    public function event(string $type, array $payload, string $operator, string $time, ?string $id = null): array
    {
        $this->seq++;
        $body = json_encode([
            'id' => $id ?? (string) Str::uuid7(), 'seq' => $this->seq, 'prev' => $this->prev, 'type' => $type, 'payload' => $payload,
            'operator' => $operator, 'device_time' => (int) CarbonImmutable::parse("2027-03-01 {$time}:00", 'America/Sao_Paulo')->getTimestampMs(),
            'grant' => $this->grant,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $hash = hash('sha256', $this->prev.$body);
        openssl_sign($hash, $der, $this->key, OPENSSL_ALGO_SHA256);
        $this->prev = $hash;

        return ['body' => (string) $body, 'hash' => $hash, 'signature' => base64_encode(EcdsaSignature::derToRaw($der))];
    }
}

/** @return array{device: FakeOfflineDevice, id: string, operator: string} */
function offlineSetup(array $s): array
{
    $fake = new FakeOfflineDevice;
    test()->putJson(api($s['org'], '/offline/pin'), ['pin' => '2580'])->assertOk();
    $id = test()->postJson(api($s['org'], '/offline/devices'), ['unit_id' => $s['unit']->id, 'name' => 'Recepção', 'public_key' => $fake->spki])->assertCreated()->json('data.id');
    $grant = test()->postJson(api($s['org'], "/offline/devices/{$id}/grant"), ['device_time_ms' => (int) now()->getTimestampMs()])->assertOk()->json('data');
    $fake->grant = $grant['grant']['id'];

    return ['device' => $fake, 'id' => $id, 'operator' => $grant['operators'][0]['membership_id'], 'grant' => $grant];
}

function syncEvents(array $s, string $device, array $events): TestResponse
{
    return test()->postJson(api($s['org'], "/offline/devices/{$device}/sync"), ['events' => $events]);
}
