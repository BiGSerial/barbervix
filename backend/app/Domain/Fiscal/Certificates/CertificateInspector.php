<?php

namespace App\Domain\Fiscal\Certificates;

use App\Exceptions\BusinessRuleException;
use Carbon\CarbonImmutable;

/**
 * Lê e confere um certificado A1 (PKCS#12) para a NFS-e. Regras do Anexo I da NFS-e Nacional
 * (certificado fora do padrão): X.509 v3, não pode ser de AC (Basic Constraints), KeyUsage com
 * "Assinatura Digital" e "Não Recusa", extensão de CNPJ (OtherName 2.16.76.1.3.3) ou CPF
 * (2.16.76.1.3.1). A raiz ICP-Brasil só é conferida se as raízes estiverem configuradas.
 */
final class CertificateInspector
{
    /** OID 2.16.76.1.3.3 (CNPJ da pessoa jurídica titular) em DER */
    private const OID_CNPJ = "\x06\x05\x60\x4c\x01\x03\x03";

    /** OID 2.16.76.1.3.1 (dados da pessoa física: nascimento(8) + CPF(11) + ...) em DER */
    private const OID_CPF = "\x06\x05\x60\x4c\x01\x03\x01";

    /**
     * @return array{cert_pem: string, key_pem: string, chain: list<string>, holder_name: string, holder_document: string, holder_type: string,
     *               serial: string, issuer: string, fingerprint_sha256: string, valid_from: CarbonImmutable, valid_to: CarbonImmutable, chain_verified: bool|null}
     */
    public static function inspect(string $pkcs12, string $password): array
    {
        $bag = [];
        if (! @openssl_pkcs12_read($pkcs12, $bag, $password)) {
            throw new BusinessRuleException('fiscal_certificate_invalid', 'Não foi possível abrir o certificado: arquivo inválido ou senha incorreta.', 422);
        }
        $certPem = (string) ($bag['cert'] ?? '');
        $keyPem = (string) ($bag['pkey'] ?? '');
        $info = $certPem !== '' ? openssl_x509_parse($certPem) : false;
        if ($info === false || $keyPem === '' || ! openssl_x509_check_private_key($certPem, $keyPem)) {
            throw new BusinessRuleException('fiscal_certificate_invalid', 'O arquivo não traz o certificado com a chave privada correspondente.', 422);
        }
        $der = self::der($certPem);
        $problems = [];
        if (($info['version'] ?? -1) !== 2) {
            $problems[] = 'versão diferente de 3';
        }
        $ext = $info['extensions'] ?? [];
        if (str_contains((string) ($ext['basicConstraints'] ?? ''), 'CA:TRUE')) {
            $problems[] = 'é certificado de Autoridade Certificadora';
        }
        $usage = (string) ($ext['keyUsage'] ?? '');
        if (! str_contains($usage, 'Digital Signature') || ! str_contains($usage, 'Non Repudiation')) {
            $problems[] = 'uso da chave sem "Assinatura Digital" e "Não Recusa"';
        }
        $holder = self::holder($der);
        if ($holder === null) {
            $problems[] = 'sem a extensão ICP-Brasil de CNPJ ou CPF';
        }
        $from = CarbonImmutable::createFromTimestampUTC((int) $info['validFrom_time_t']);
        $to = CarbonImmutable::createFromTimestampUTC((int) $info['validTo_time_t']);
        if ($to->isPast()) {
            $problems[] = 'vencido em '.$to->setTimezone('America/Sao_Paulo')->format('d/m/Y');
        } elseif ($from->isFuture()) {
            $problems[] = 'ainda não é válido';
        }
        if ($problems !== []) {
            throw new BusinessRuleException('fiscal_certificate_invalid', 'Certificado fora do padrão da NFS-e: '.implode('; ', $problems).'.', 422);
        }

        return [
            'cert_pem' => $certPem, 'key_pem' => $keyPem, 'chain' => array_values(array_map('strval', $bag['extracerts'] ?? [])),
            'holder_name' => mb_substr((string) ($info['subject']['CN'] ?? ''), 0, 200), 'holder_document' => $holder['document'], 'holder_type' => $holder['type'],
            'serial' => (string) ($info['serialNumberHex'] ?? $info['serialNumber'] ?? ''), 'issuer' => mb_substr((string) ($info['issuer']['CN'] ?? ''), 0, 300),
            'fingerprint_sha256' => hash('sha256', $der), 'valid_from' => $from, 'valid_to' => $to, 'chain_verified' => self::chain($certPem, $bag['extracerts'] ?? []),
        ];
    }

    /**
     * CNPJ (14, alfanumérico) ou CPF (11) do titular, pela extensão OtherName da ICP-Brasil.
     *
     * @return array{type: string, document: string}|null
     */
    public static function holder(string $der): ?array
    {
        foreach ([[self::OID_CNPJ, 'cnpj'], [self::OID_CPF, 'cpf']] as [$oid, $type]) {
            $pos = strpos($der, $oid);
            if ($pos === false) {
                continue;
            }
            $value = self::otherNameValue(substr($der, $pos + strlen($oid), 120));
            if ($value === null) {
                continue;
            }
            if ($type === 'cnpj' && preg_match('/^[0-9A-Z]{12}[0-9]{2}$/', strtoupper($value))) {
                return ['type' => 'cnpj', 'document' => strtoupper($value)];
            }
            // pessoa física: data de nascimento (8) seguida do CPF (11)
            if ($type === 'cpf' && preg_match('/^[0-9]{8}([0-9]{11})/', $value, $m)) {
                return ['type' => 'cpf', 'document' => $m[1]];
            }
        }

        return null;
    }

    /** Depois do OID vem [0] EXPLICIT com uma string (OCTET/PRINTABLE/UTF8/IA5). */
    private static function otherNameValue(string $bytes): ?string
    {
        $i = 0;
        if (($bytes[$i] ?? '') !== "\xa0") {
            return null;
        }
        $i++;
        [, $i] = self::length($bytes, $i);
        $tag = ord($bytes[$i] ?? "\0");
        if (! in_array($tag, [0x04, 0x13, 0x0C, 0x16], true)) {
            return null;
        }
        $i++;
        [$len, $i] = self::length($bytes, $i);

        return $len > 0 && $len <= 100 ? substr($bytes, $i, $len) : null;
    }

    /** @return array{0: int, 1: int} */
    private static function length(string $b, int $i): array
    {
        $first = ord($b[$i] ?? "\0");
        if ($first < 0x80) {
            return [$first, $i + 1];
        }
        $n = $first & 0x7F;
        $len = 0;
        for ($k = 1; $k <= $n; $k++) {
            $len = ($len << 8) | ord($b[$i + $k] ?? "\0");
        }

        return [$len, $i + 1 + $n];
    }

    public static function der(string $pem): string
    {
        $body = (string) preg_replace('/-----(BEGIN|END) CERTIFICATE-----|\s+/', '', $pem);

        return (string) base64_decode($body, true);
    }

    /** @param  array<int, string>  $extra */
    private static function chain(string $certPem, array $extra): ?bool
    {
        $roots = config('fiscal.nfse.icp_roots_path');
        if (! is_string($roots) || $roots === '' || ! is_readable($roots)) {
            return null; // sem raízes configuradas: não afirma nada sobre a cadeia
        }
        $untrusted = null;
        if ($extra !== []) {
            $untrusted = (string) tempnam(sys_get_temp_dir(), 'icp');
            file_put_contents($untrusted, implode("\n", $extra));
        }
        try {
            return openssl_x509_checkpurpose($certPem, X509_PURPOSE_ANY, [$roots], $untrusted) === true;
        } finally {
            if ($untrusted !== null) {
                @unlink($untrusted);
            }
        }
    }
}
