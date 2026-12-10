<?php

namespace App\Domain\Fiscal\Nfse;

use DOMDocument;

/**
 * Validação local da DPS contra o XSD oficial 1.02. Sem rede: o carregador de entidades só abre
 * arquivos da pasta dos esquemas; DTD rejeitado.
 */
final class NfseSchema
{
    public const ROOT = 'DPS_v1.02.xsd';

    /** Arquivos esperados do pacote oficial (o instalador só extrai estes). */
    public const FILES = ['DPS_v1.02.xsd', 'tiposComplexos_v1.02.xsd', 'tiposSimples_v1.02.xsd', 'xmldsig-core-schema.xsd',
        'NFSe_v1.02.xsd', 'evento_v1.02.xsd', 'pedRegEvento_v1.02.xsd', 'tiposEventos_v1.02.xsd', 'tiposCnc_v1.02.xsd', 'CNC_v1.00.xsd'];

    public const EVENT_ROOT = 'pedRegEvento_v1.02.xsd';

    public static function path(): string
    {
        return rtrim((string) config('fiscal.nfse.schema_path'), '/');
    }

    public static function installed(): bool
    {
        return is_file(self::path().'/'.self::ROOT) && is_file(self::path().'/tiposComplexos_v1.02.xsd') && is_file(self::path().'/tiposSimples_v1.02.xsd')
            && is_file(self::path().'/xmldsig-core-schema.xsd') && is_file(self::path().'/'.self::EVENT_ROOT);
    }

    /** @return list<string> mensagens do libxml (vazia = válido) */
    public static function validate(string $xml, ?string $root = null): array
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            return ['DTD não é permitido.'];
        }
        $dir = realpath(self::path()) ?: self::path();
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        libxml_set_external_entity_loader(function (?string $public, string $system) use ($dir) {
            $candidate = realpath(str_starts_with($system, '/') ? $system : $dir.'/'.basename($system));

            return $candidate !== false && str_starts_with($candidate, $dir.'/') ? $candidate : null;
        });
        try {
            $doc = new DOMDocument;
            if (! $doc->loadXML($xml, LIBXML_NONET)) {
                return self::errors();
            }

            return $doc->schemaValidate($dir.'/'.($root ?? self::ROOT)) ? [] : self::errors();
        } finally {
            libxml_set_external_entity_loader(null);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return list<string> */
    private static function errors(): array
    {
        $out = array_map(fn (\LibXMLError $e) => 'linha '.$e->line.': '.trim($e->message), libxml_get_errors());

        return $out === [] ? ['XML inválido.'] : array_slice($out, 0, 20);
    }
}
