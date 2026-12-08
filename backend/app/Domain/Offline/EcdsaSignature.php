<?php

namespace App\Domain\Offline;

/**
 * Conversões para verificar no PHP (OpenSSL) assinaturas ECDSA P-256 feitas pelo WebCrypto:
 * o navegador entrega r||s (64 bytes, IEEE P1363); o OpenSSL espera DER.
 */
final class EcdsaSignature
{
    public static function verify(string $message, string $rawSignatureBase64, string $publicKeyPem): bool
    {
        $raw = base64_decode($rawSignatureBase64, true);
        if ($raw === false || strlen($raw) !== 64) {
            return false;
        }

        return openssl_verify($message, self::rawToDer($raw), $publicKeyPem, OPENSSL_ALGO_SHA256) === 1;
    }

    public static function rawToDer(string $raw): string
    {
        $int = function (string $bytes): string {
            $bytes = ltrim($bytes, "\x00");
            if ($bytes === '' || ord($bytes[0]) > 0x7F) {
                $bytes = "\x00".$bytes;
            }

            return "\x02".chr(strlen($bytes)).$bytes;
        };
        $seq = $int(substr($raw, 0, 32)).$int(substr($raw, 32, 32));

        return "\x30".chr(strlen($seq)).$seq;
    }

    public static function derToRaw(string $der): string
    {
        $offset = 2;
        $parts = [];
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$offset + 1]);
            $parts[] = str_pad(ltrim(substr($der, $offset + 2, $len), "\x00"), 32, "\x00", STR_PAD_LEFT);
            $offset += 2 + $len;
        }

        return $parts[0].$parts[1];
    }

    /** Chave pública SPKI (base64, como exportada pelo WebCrypto) em PEM, se for EC P-256. */
    public static function pemFromSpki(string $spkiBase64): ?string
    {
        $der = base64_decode($spkiBase64, true);
        if ($der === false || strlen($der) < 60 || strlen($der) > 200) {
            return null;
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            return null;
        }
        $details = openssl_pkey_get_details($key);

        return ($details !== false && $details['type'] === OPENSSL_KEYTYPE_EC && ($details['ec']['curve_name'] ?? null) === 'prime256v1') ? $pem : null;
    }
}
