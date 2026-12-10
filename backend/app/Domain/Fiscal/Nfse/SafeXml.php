<?php

namespace App\Domain\Fiscal\Nfse;

use DOMDocument;
use RuntimeException;

/**
 * Leitura defensiva de XML e dos campos "XmlGZipB64" das APIs (base64 de gzip): base64 estrito,
 * limite de bytes antes e depois de descompactar (bomba gzip), sem DTD, sem entidades, sem rede.
 */
final class SafeXml
{
    public static function load(string $xml): DOMDocument
    {
        $max = (int) config('fiscal.nfse.max_xml_bytes', 5 * 1024 * 1024);
        if ($xml === '' || strlen($xml) > $max) {
            throw new RuntimeException('xml_size');
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            throw new RuntimeException('xml_dtd');
        }
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! $ok || $doc->doctype !== null || $doc->documentElement === null) {
            throw new RuntimeException('xml_unreadable');
        }

        return $doc;
    }

    /** base64(gzip(xml)) → xml, com limites. */
    public static function fromGzipB64(string $value): string
    {
        $max = (int) config('fiscal.nfse.max_xml_bytes', 5 * 1024 * 1024);
        if ($value === '' || strlen($value) > (int) ceil($max * 1.4)) {
            throw new RuntimeException('payload_size');
        }
        $bin = base64_decode($value, true);
        if ($bin === false || ! str_starts_with($bin, "\x1f\x8b")) {
            throw new RuntimeException('payload_encoding');
        }
        $xml = @gzdecode($bin, $max + 1);
        if ($xml === false || strlen($xml) > $max) {
            throw new RuntimeException('payload_size');
        }

        return $xml;
    }

    /** xml → base64(gzip(xml)), sem reserializar os bytes (assinatura preservada). */
    public static function toGzipB64(string $xml): string
    {
        return base64_encode((string) gzencode($xml, 9));
    }

    /**
     * Conteúdo de um documento distribuído pelo ADN: o contrato não descreve o formato de
     * `ArquivoXml`; aceita base64 de gzip (como as demais APIs) ou XML direto, e nada além disso.
     */
    public static function fromDistribution(string $value): string
    {
        $trim = ltrim($value);
        if (str_starts_with($trim, '<')) {
            self::load($trim);

            return $trim;
        }

        return self::fromGzipB64($value);
    }

    /** Texto do primeiro elemento com este nome local (namespace da NFS-e ou qualquer um). */
    public static function first(DOMDocument $doc, string $localName): ?string
    {
        $list = $doc->getElementsByTagNameNS('*', $localName);
        $node = $list->item(0);

        return $node === null ? null : trim($node->textContent);
    }
}
