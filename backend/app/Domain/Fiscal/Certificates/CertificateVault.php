<?php

namespace App\Domain\Fiscal\Certificates;

use App\Exceptions\BusinessRuleException;
use App\Models\FiscalCertificate;
use Illuminate\Encryption\Encrypter;

/**
 * Guarda do certificado A1: PFX e senha cifrados com chave própria (FISCAL_CERT_KEY, AES-256-GCM),
 * separada da APP_KEY. Para o mTLS, a chave vai para arquivo temporário 0600 (memória quando
 * houver /dev/shm), apagado no finally. Caminho, senha e conteúdo nunca vão para log.
 */
final class CertificateVault
{
    public static function encrypt(string $value): string
    {
        return self::encrypter()->encryptString($value);
    }

    public static function decrypt(string $value): string
    {
        return self::encrypter()->decryptString($value);
    }

    /** @return array{cert_pem: string, key_pem: string, chain: list<string>} */
    public static function open(FiscalCertificate $certificate): array
    {
        $bag = [];
        if (! @openssl_pkcs12_read(self::decrypt($certificate->pkcs12), $bag, self::decrypt($certificate->password))) {
            throw new BusinessRuleException('fiscal_certificate_invalid', 'O certificado guardado não abriu. Envie de novo.', 422);
        }

        return ['cert_pem' => (string) $bag['cert'], 'key_pem' => (string) $bag['pkey'], 'chain' => array_values(array_map('strval', $bag['extracerts'] ?? []))];
    }

    /**
     * Executa com os arquivos PEM do mTLS e apaga em seguida, mesmo com erro.
     *
     * @template T
     *
     * @param  callable(string $certFile, string $keyFile): T  $callback
     * @return T
     */
    public static function withFiles(FiscalCertificate $certificate, callable $callback): mixed
    {
        $pem = self::open($certificate);
        $dir = is_dir('/dev/shm') && is_writable('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $old = umask(0077);
        $cert = (string) tempnam($dir, 'bvc');
        $key = (string) tempnam($dir, 'bvk');
        umask($old);
        try {
            chmod($cert, 0600);
            chmod($key, 0600);
            file_put_contents($cert, $pem['cert_pem']."\n".implode("\n", $pem['chain']));
            file_put_contents($key, $pem['key_pem']);

            return $callback($cert, $key);
        } finally {
            foreach ([$cert, $key] as $f) {
                if (is_file($f)) {
                    file_put_contents($f, str_repeat("\0", (int) filesize($f)));
                    @unlink($f);
                }
            }
        }
    }

    private static function encrypter(): Encrypter
    {
        $key = (string) config('fiscal.certificate_key');
        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : base64_decode($key, true);
        if ($raw === false || strlen($raw) !== 32 || hash_equals((string) config('app.key'), $key)) {
            throw new BusinessRuleException('fiscal_certificate_key_missing', 'Chave de proteção dos certificados (FISCAL_CERT_KEY) ausente ou inválida no servidor.', 500);
        }

        return new Encrypter($raw, 'aes-256-gcm');
    }
}
