<?php

namespace App\Actions\Fiscal;

use App\Audit\AuditLogger;
use App\Domain\Fiscal\Certificates\CertificateInspector;
use App\Domain\Fiscal\Certificates\CertificateVault;
use App\Exceptions\BusinessRuleException;
use App\Models\FiscalCertificate;
use App\Models\FiscalEntity;
use Illuminate\Support\Facades\DB;

/**
 * Certificado A1 da empresa. "own": titular com a mesma raiz de CNPJ (8 primeiros caracteres) da
 * empresa. "delegated": certificado de terceiro (contador) com procuração eletrônica no Sistema
 * Nacional; a procuração não é verificável daqui e o próprio governo recusa sem ela (E2245).
 * Auditoria guarda impressão digital e validade, nunca o arquivo ou a senha.
 */
final class ManageFiscalCertificate
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function upload(FiscalEntity $entity, string $pkcs12, string $password, string $mode): FiscalCertificate
    {
        if (strlen($pkcs12) > 64 * 1024) {
            throw new BusinessRuleException('fiscal_certificate_invalid', 'Arquivo grande demais para um certificado A1.', 422);
        }
        $info = CertificateInspector::inspect($pkcs12, $password);
        $cnpj = strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $entity->cnpj));
        $sameRoot = $info['holder_type'] === 'cnpj' && substr($info['holder_document'], 0, 8) === substr($cnpj, 0, 8);
        if ($mode === 'own' && ! $sameRoot) {
            throw new BusinessRuleException('fiscal_certificate_holder', 'O certificado não é desta empresa (raiz do CNPJ diferente). Se for do contador, marque como procuração.', 422);
        }
        if ($info['valid_to']->lt(now()->addDays(1))) {
            throw new BusinessRuleException('fiscal_certificate_invalid', 'Certificado vence em menos de um dia.', 422);
        }

        return DB::transaction(function () use ($entity, $pkcs12, $password, $mode, $info) {
            $previous = FiscalCertificate::query()->where('fiscal_entity_id', $entity->id)->where('status', FiscalCertificate::ACTIVE)->lockForUpdate()->first();
            $previous?->forceFill(['status' => 'replaced'])->save();
            $cert = FiscalCertificate::query()->create([
                'fiscal_entity_id' => $entity->id, 'mode' => $mode, 'pkcs12' => CertificateVault::encrypt($pkcs12), 'password' => CertificateVault::encrypt($password),
                'holder_name' => $info['holder_name'], 'holder_document' => $info['holder_document'], 'holder_type' => $info['holder_type'],
                'serial' => mb_substr($info['serial'], 0, 80), 'issuer' => $info['issuer'], 'fingerprint_sha256' => $info['fingerprint_sha256'],
                'valid_from' => $info['valid_from'], 'valid_to' => $info['valid_to'], 'status' => FiscalCertificate::ACTIVE, 'uploaded_by' => auth()->id(),
            ]);
            $this->audit->record('fiscal.certificate_uploaded', $cert, $previous !== null ? ['fingerprint' => $previous->fingerprint_sha256] : null,
                ['fingerprint' => $cert->fingerprint_sha256, 'mode' => $mode, 'valid_to' => $cert->valid_to->toIso8601String(), 'chain_verified' => $info['chain_verified']]);

            return $cert;
        });
    }

    public function revoke(FiscalCertificate $cert, string $reason): FiscalCertificate
    {
        return DB::transaction(function () use ($cert, $reason) {
            $locked = FiscalCertificate::query()->whereKey($cert->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== FiscalCertificate::ACTIVE) {
                throw new BusinessRuleException('invalid_transition', 'Certificado já desativado.', 409);
            }
            // descarta o conteúdo cifrado: certificado desativado não volta a assinar
            $locked->forceFill(['status' => 'revoked', 'revoked_reason' => $reason, 'pkcs12' => '', 'password' => ''])->save();
            $this->audit->record('fiscal.certificate_revoked', $locked, ['status' => FiscalCertificate::ACTIVE], ['status' => 'revoked', 'reason' => $reason]);

            return $locked;
        });
    }
}
