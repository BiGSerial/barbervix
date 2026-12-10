<?php

namespace App\Domain\Fiscal\Providers;

use App\Models\FiscalCertificate;

/**
 * Contrato do emissor de documentos fiscais de serviço. A implementação nacional segue os
 * manuais SEFIN/ADN da NFS-e Nacional; outro provedor (municipal) teria a sua.
 */
interface FiscalProvider
{
    /** Cópia que registra as tentativas ligadas a este documento. */
    public function forDocument(?string $documentId): static;

    /** Transmite a DPS assinada (síncrono): ok traz access_key e nfse_xml. */
    public function submitDps(FiscalCertificate $certificate, string $environment, string $signedDpsXml): ProviderResponse;

    /** Consulta pelo Id da DPS: ok traz access_key quando a NFS-e foi gerada. */
    public function findByDps(FiscalCertificate $certificate, string $environment, string $dpsId): ProviderResponse;

    /** Consulta a NFS-e pela chave: ok traz nfse_xml. */
    public function getNfse(FiscalCertificate $certificate, string $environment, string $accessKey): ProviderResponse;

    /** Registra evento (pedido assinado): ok traz event_xml. */
    public function registerEvent(FiscalCertificate $certificate, string $environment, string $accessKey, string $signedRequestXml): ProviderResponse;

    /** Consulta um evento já registrado (tipo de 6 dígitos, sequência começando em 1): ok traz event_xml. */
    public function getEvent(FiscalCertificate $certificate, string $environment, string $accessKey, string $type, int $sequence): ProviderResponse;

    /** Distribuição por NSU a partir do informado: ok traz documents (lista) e status. */
    public function distribution(FiscalCertificate $certificate, string $environment, int $nsu, ?string $cnpj = null): ProviderResponse;

    /** Parâmetros do convênio do município (adesão ao emissor nacional). */
    public function municipalAgreement(FiscalCertificate $certificate, string $environment, string $cityIbge): ProviderResponse;
}
