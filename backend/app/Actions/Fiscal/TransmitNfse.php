<?php

namespace App\Actions\Fiscal;

use App\Audit\AuditLogger;
use App\Domain\Fiscal\Certificates\CertificateVault;
use App\Domain\Fiscal\Nfse\EventBuilder;
use App\Domain\Fiscal\Nfse\NfseSchema;
use App\Domain\Fiscal\Nfse\SafeXml;
use App\Domain\Fiscal\Nfse\XmlSigner;
use App\Domain\Fiscal\Providers\FiscalProvider;
use App\Domain\Fiscal\Providers\ProviderResponse;
use App\Exceptions\BusinessRuleException;
use App\Jobs\SubmitNfse;
use App\Models\FiscalCertificate;
use App\Models\FiscalEntity;
use App\Models\NfseDocument;
use App\Models\NfseEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Ciclo da NFS-e no Sistema Nacional: assina a DPS validada, transmite (síncrono no governo, em
 * fila aqui), interpreta a resposta, recupera transmissões sem resposta por consulta (nunca
 * reenvia às cegas), cancela por evento e conclui a substituição.
 *
 * Regra de ouro da recuperação: um POST sem resposta confiável deixa a DPS "unknown"; só se
 * transmite de novo depois que GET /dps/{id} responder 404 (DPS não processada), e com o mesmo
 * Id/número (o Sistema Nacional recusa duplicidade).
 */
final class TransmitNfse
{
    /** Uma transmissão sem resposta só é dada como não processada depois deste intervalo. */
    public const SETTLE_SECONDS = 120;

    public const MAX_ATTEMPTS = 5;

    public function __construct(private readonly AuditLogger $audit, private readonly FiscalProvider $provider) {}

    /** Assina a DPS e põe na fila. */
    public function queue(NfseDocument $doc): NfseDocument
    {
        if (! config('fiscal.nfse.transmission_enabled')) {
            throw new BusinessRuleException('nfse_transmission_disabled', 'A comunicação com o Sistema Nacional da NFS-e está desligada neste servidor. O rascunho continua válido.', 409);
        }

        return DB::transaction(function () use ($doc) {
            $locked = NfseDocument::query()->whereKey($doc->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== NfseDocument::PREPARED) {
                throw new BusinessRuleException('invalid_transition', 'Só um rascunho validado pode ser transmitido.', 409);
            }
            $entity = FiscalEntity::query()->whereKey($locked->fiscal_entity_id)->firstOrFail();
            $cert = self::certificateFor($entity);
            $pem = CertificateVault::open($cert);
            try {
                $signed = XmlSigner::sign($locked->xml, 'infDPS', $pem['cert_pem'], $pem['key_pem']);
            } catch (RuntimeException) {
                throw new BusinessRuleException('nfse_signature_failed', 'Não foi possível assinar a DPS com o certificado.', 422);
            }
            $errors = NfseSchema::validate($signed);
            if ($errors !== []) {
                throw new BusinessRuleException('fiscal_schema_invalid', 'A DPS assinada não passou no XSD oficial.', 422, null, ['errors' => $errors]);
            }
            $locked->forceFill(['status' => NfseDocument::QUEUED, 'signed_xml' => $signed, 'signed_sha256' => hash('sha256', $signed),
                'certificate_id' => $cert->id, 'last_error_code' => null, 'last_error_message' => null])->save();
            $this->audit->record('nfse.dps_queued', $locked, ['status' => NfseDocument::PREPARED],
                ['status' => NfseDocument::QUEUED, 'dps_id' => $locked->dps_id, 'certificate' => $cert->fingerprint_sha256], $locked->unit_id);
            SubmitNfse::dispatch($locked->organization_id, $locked->id)->afterCommit();

            return $locked;
        });
    }

    /** Executado pela fila: transmite uma vez e registra o resultado. */
    public function submit(string $documentId): void
    {
        $doc = DB::transaction(function () use ($documentId) {
            $d = NfseDocument::query()->whereKey($documentId)->lockForUpdate()->first();
            if ($d === null || $d->status !== NfseDocument::QUEUED || $d->attempts >= self::MAX_ATTEMPTS) {
                return null;
            }
            $d->forceFill(['status' => NfseDocument::SUBMITTING, 'attempts' => $d->attempts + 1, 'submitted_at' => now()])->save();

            return $d;
        });
        if ($doc === null) {
            return;
        }
        $cert = FiscalCertificate::query()->whereKey($doc->certificate_id)->firstOrFail();
        try {
            $r = $this->provider->forDocument($doc->id)->submitDps($cert, $doc->environment, (string) $doc->signed_xml);
        } catch (BusinessRuleException $e) {
            // transmissão desligada depois de enfileirar: nada saiu; volta para a fila parada
            $this->settle($doc->id, NfseDocument::SUBMITTING, function (NfseDocument $d) use ($e): void {
                $d->forceFill(['status' => NfseDocument::QUEUED, 'attempts' => max(0, $d->attempts - 1),
                    'last_error_code' => $e->errorCode, 'last_error_message' => mb_substr($e->getMessage(), 0, 300)]);
            });

            return;
        }
        $this->applySubmit($doc->id, NfseDocument::SUBMITTING, $r);
    }

    /**
     * Resolve DPS sem resposta: consulta pelo Id. Encontrada → busca a NFS-e; 404 depois do
     * intervalo de assentamento → volta para a fila (mesmo Id); demais → continua "unknown".
     */
    public function recover(string $documentId): void
    {
        $doc = NfseDocument::query()->whereKey($documentId)->first();
        if ($doc === null || ! in_array($doc->status, [NfseDocument::UNKNOWN, NfseDocument::SUBMITTING], true)) {
            return;
        }
        if ($doc->submitted_at !== null && $doc->submitted_at->diffInSeconds(now()) < self::SETTLE_SECONDS) {
            return;
        }
        $cert = FiscalCertificate::query()->whereKey($doc->certificate_id)->firstOrFail();
        $provider = $this->provider->forDocument($doc->id);
        $found = $provider->findByDps($cert, $doc->environment, $doc->dps_id);
        if ($found->ok()) {
            $nfse = $provider->getNfse($cert, $doc->environment, (string) $found->data['access_key']);
            if ($nfse->ok()) {
                $this->applySubmit($doc->id, $doc->status, new ProviderResponse('ok', $nfse->httpStatus, ['access_key' => $found->data['access_key'], 'nfse_xml' => $nfse->data['nfse_xml']]), recovered: true);
            }

            return;
        }
        if ($found->outcome === 'not_found') {
            $this->settle($doc->id, $doc->status, function (NfseDocument $d) {
                if ($d->attempts >= self::MAX_ATTEMPTS) {
                    $d->forceFill(['status' => NfseDocument::UNKNOWN, 'last_error_code' => 'limite_tentativas', 'last_error_message' => 'Limite de tentativas atingido; confira no portal antes de agir.']);

                    return;
                }
                $d->forceFill(['status' => NfseDocument::QUEUED, 'last_error_code' => 'dps_nao_processada', 'last_error_message' => 'O Sistema Nacional não recebeu a DPS; nova transmissão na fila.']);
                SubmitNfse::dispatch($d->organization_id, $d->id)->afterCommit();
            });
        }
    }

    public function cancel(NfseDocument $doc, string $reasonCode, string $reason): NfseEvent
    {
        if (! config('fiscal.nfse.transmission_enabled')) {
            throw new BusinessRuleException('nfse_transmission_disabled', 'A comunicação com o Sistema Nacional da NFS-e está desligada neste servidor.', 409);
        }
        if (! isset(EventBuilder::CANCEL_REASONS[$reasonCode])) {
            throw new BusinessRuleException('validation_failed', 'Motivo de cancelamento inválido.', 422, ['reason_code' => ['Use 1, 2 ou 9.']]);
        }
        $event = DB::transaction(function () use ($doc, $reasonCode, $reason) {
            $locked = NfseDocument::query()->whereKey($doc->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== NfseDocument::AUTHORIZED || $locked->access_key === null) {
                throw new BusinessRuleException('invalid_transition', 'Só uma NFS-e autorizada pode ser cancelada.', 409);
            }
            $entity = FiscalEntity::query()->whereKey($locked->fiscal_entity_id)->firstOrFail();
            $cert = self::certificateFor($entity);
            $built = EventBuilder::cancel($locked->access_key, $cert->holder_document, $locked->environment, $reasonCode, $reason, CarbonImmutable::now());
            $pem = CertificateVault::open($cert);
            $signed = XmlSigner::sign($built['xml'], 'infPedReg', $pem['cert_pem'], $pem['key_pem']);
            $errors = NfseSchema::validate($signed, NfseSchema::EVENT_ROOT);
            if ($errors !== []) {
                throw new BusinessRuleException('fiscal_schema_invalid', 'O pedido de cancelamento não passou no XSD oficial.', 422, null, ['errors' => $errors]);
            }
            $existing = NfseEvent::query()->where('request_id', $built['id'])->first();
            if ($existing !== null && $existing->status !== 'rejected') {
                throw new BusinessRuleException('fiscal_document_duplicate', 'Já há um pedido de cancelamento desta nota.', 409);
            }
            $existing?->delete();
            $event = NfseEvent::query()->create(['document_id' => $locked->id, 'type' => EventBuilder::CANCEL, 'request_id' => $built['id'], 'status' => 'pending',
                'request_xml' => $signed, 'requested_by' => auth()->id()]);
            $locked->forceFill(['status' => NfseDocument::CANCEL_PENDING, 'cancel_reason_code' => $reasonCode, 'cancel_reason' => $reason, 'certificate_id' => $cert->id])->save();
            $this->audit->record('nfse.cancel_requested', $locked, ['status' => NfseDocument::AUTHORIZED], ['status' => NfseDocument::CANCEL_PENDING, 'reason_code' => $reasonCode, 'reason' => $reason], $locked->unit_id);

            return $event;
        });
        $this->sendEvent($event->id);

        return $event->refresh();
    }

    /** Transmite (ou consulta, se já houve tentativa sem resposta) o pedido de cancelamento. */
    public function sendEvent(string $eventId): void
    {
        $event = NfseEvent::query()->whereKey($eventId)->firstOrFail();
        if (! in_array($event->status, ['pending', 'unknown'], true)) {
            return;
        }
        $doc = NfseDocument::query()->whereKey($event->document_id)->firstOrFail();
        $cert = FiscalCertificate::query()->whereKey($doc->certificate_id)->firstOrFail();
        $provider = $this->provider->forDocument($doc->id);
        $r = $event->status === 'unknown'
            ? $provider->getEvent($cert, $doc->environment, (string) $doc->access_key, $event->type, 1)
            : $provider->registerEvent($cert, $doc->environment, (string) $doc->access_key, $event->request_xml);
        if ($event->status === 'unknown' && $r->outcome === 'not_found') {
            $r = $provider->registerEvent($cert, $doc->environment, (string) $doc->access_key, $event->request_xml);
        }
        DB::transaction(function () use ($event, $r) {
            $e = NfseEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $d = NfseDocument::query()->whereKey($e->document_id)->lockForUpdate()->firstOrFail();
            if ($d->status !== NfseDocument::CANCEL_PENDING) {
                return;
            }
            $err = $r->firstError();
            if ($r->ok()) {
                $e->forceFill(['status' => 'registered', 'event_xml' => $r->data['event_xml'], 'error_code' => null, 'error_message' => null])->save();
                $d->forceFill(['status' => NfseDocument::CANCELLED, 'cancelled_at' => now()])->save();
                $this->audit->record('nfse.cancelled', $d, ['status' => NfseDocument::CANCEL_PENDING], ['status' => NfseDocument::CANCELLED, 'access_key' => $d->access_key], $d->unit_id);
            } elseif (in_array($r->outcome, ['rejected', 'error'], true)) {
                $e->forceFill(['status' => 'rejected', 'error_code' => $err['code'] ?? $r->outcome, 'error_message' => $err['message'] ?? null])->save();
                $d->forceFill(['status' => NfseDocument::AUTHORIZED, 'last_error_code' => $err['code'] ?? $r->outcome, 'last_error_message' => $err['message'] ?? null])->save();
                $this->audit->record('nfse.cancel_rejected', $d, ['status' => NfseDocument::CANCEL_PENDING], ['status' => NfseDocument::AUTHORIZED, 'codes' => $r->codes()], $d->unit_id);
            } else {
                $e->forceFill(['status' => 'unknown', 'error_code' => $err['code'] ?? 'sem_resposta', 'error_message' => $err['message'] ?? null])->save();
            }
        });
    }

    /** Interpreta a resposta da emissão (direta ou recuperada por consulta). */
    private function applySubmit(string $documentId, string $expectedStatus, ProviderResponse $r, bool $recovered = false): void
    {
        $this->settle($documentId, $expectedStatus, function (NfseDocument $d) use ($r, $recovered) {
            $err = $r->firstError();
            if ($r->ok()) {
                $parsed = self::authorizedData((string) $r->data['nfse_xml'], (string) $r->data['access_key'], $d->dps_id);
                if ($parsed === null) {
                    $d->forceFill(['status' => NfseDocument::UNKNOWN, 'last_error_code' => 'nfse_inconsistente', 'last_error_message' => 'O XML devolvido não corresponde a esta DPS; confira no portal.']);

                    return;
                }
                $d->forceFill(['status' => NfseDocument::AUTHORIZED, 'access_key' => $r->data['access_key'], 'authorized_xml' => $r->data['nfse_xml'],
                    'authorized_sha256' => hash('sha256', (string) $r->data['nfse_xml']), 'nfse_number' => $parsed['number'], 'authorized_at' => now(),
                    'last_error_code' => null, 'last_error_message' => null]);
                $this->audit->record('nfse.authorized', $d, null, ['access_key' => $r->data['access_key'], 'number' => $parsed['number'], 'recovered' => $recovered], $d->unit_id);
                if ($d->replaces_document_id !== null) {
                    $old = NfseDocument::query()->whereKey($d->replaces_document_id)->lockForUpdate()->first();
                    if ($old !== null && $old->status === NfseDocument::AUTHORIZED) {
                        $old->forceFill(['status' => NfseDocument::REPLACED])->save();
                        $this->audit->record('nfse.replaced', $old, ['status' => NfseDocument::AUTHORIZED], ['status' => NfseDocument::REPLACED, 'by' => $r->data['access_key']], $old->unit_id);
                    }
                }

                return;
            }
            if (in_array($r->outcome, ['rejected', 'error'], true)) {
                $d->forceFill(['status' => NfseDocument::REJECTED, 'last_error_code' => $err['code'] ?? $r->outcome, 'last_error_message' => $err['message'] ?? null]);
                $this->audit->record('nfse.rejected', $d, null, ['codes' => $r->codes(), 'http' => $r->httpStatus], $d->unit_id);

                return;
            }
            $d->forceFill(['status' => NfseDocument::UNKNOWN, 'last_error_code' => $err['code'] ?? 'sem_resposta', 'last_error_message' => $err['message'] ?? 'Sem resposta confiável; será consultado.']);
        });
    }

    /** @param  callable(NfseDocument): void  $change */
    private function settle(string $documentId, string $expectedStatus, callable $change): void
    {
        DB::transaction(function () use ($documentId, $expectedStatus, $change) {
            $d = NfseDocument::query()->whereKey($documentId)->lockForUpdate()->firstOrFail();
            if ($d->status !== $expectedStatus) {
                return; // outro processo já concluiu
            }
            $change($d);
            $d->save();
        });
    }

    /** @return array{number: string|null}|null confere chave e DPS de origem no XML autorizado */
    public static function authorizedData(string $xml, string $accessKey, string $dpsId): ?array
    {
        try {
            $doc = SafeXml::load($xml);
        } catch (RuntimeException) {
            return null;
        }
        $inf = $doc->getElementsByTagNameNS('*', 'infNFSe')->item(0);
        $dps = $doc->getElementsByTagNameNS('*', 'infDPS')->item(0);
        if (! $inf instanceof \DOMElement || ! $dps instanceof \DOMElement || $inf->getAttribute('Id') !== 'NFS'.$accessKey || $dps->getAttribute('Id') !== $dpsId) {
            return null;
        }

        return ['number' => SafeXml::first($doc, 'nNFSe')];
    }

    public static function certificateFor(FiscalEntity $entity): FiscalCertificate
    {
        $cert = FiscalCertificate::activeFor($entity->id);
        if ($cert === null || ! $cert->usable()) {
            throw new BusinessRuleException('fiscal_certificate_missing', 'Sem certificado digital válido para esta empresa.', 422);
        }

        return $cert;
    }
}
