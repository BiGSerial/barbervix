<?php

namespace App\Domain\Fiscal\Nfse;

use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;

/**
 * Pedido de registro de evento (pedRegEvento, XSD 1.02). Só o cancelamento (e101101) é gerado
 * aqui; o cancelamento por substituição (e105102) é gerado pelo próprio Sistema Nacional quando a
 * DPS substituta traz o grupo subst (Manual SEFIN, POST /nfse).
 */
final class EventBuilder
{
    public const CANCEL = '101101';

    /** TSCodJustCanc (XSD 1.02) */
    public const CANCEL_REASONS = ['1' => 'Erro na emissão', '2' => 'Serviço não prestado', '9' => 'Outros'];

    /** @return array{xml: string, id: string} */
    public static function cancel(string $accessKey, string $authorDocument, string $environment, string $reasonCode, string $reason, CarbonImmutable $at): array
    {
        if (! preg_match('/^[0-9]{9}[0-9A-Z]{14}[0-9]{22}[0-9A-Z]{4}[0-9]$/', $accessKey)) {
            throw new InvalidArgumentException('access_key');
        }
        if (! isset(self::CANCEL_REASONS[$reasonCode])) {
            throw new InvalidArgumentException('reason_code');
        }
        $id = 'PRE'.$accessKey.self::CANCEL;
        $doc = new DOMDocument('1.0', 'UTF-8');
        $root = $doc->createElementNS(DpsBuilder::NS, 'pedRegEvento');
        $root->setAttribute('versao', (string) config('fiscal.nfse.schema_version'));
        $doc->appendChild($root);
        $inf = self::el($doc, $root, 'infPedReg');
        $inf->setAttribute('Id', $id);
        self::el($doc, $inf, 'tpAmb', $environment === 'production' ? '1' : '2');
        self::el($doc, $inf, 'verAplic', (string) config('fiscal.nfse.app_version'));
        // TSDateTimeUTC aceita só offsets inteiros: horário de Brasília (-03:00)
        self::el($doc, $inf, 'dhEvento', $at->setTimezone('America/Sao_Paulo')->format('Y-m-d\TH:i:sP'));
        self::el($doc, $inf, strlen($authorDocument) === 11 ? 'CPFAutor' : 'CNPJAutor', $authorDocument);
        self::el($doc, $inf, 'chNFSe', $accessKey);
        $e = self::el($doc, $inf, 'e'.self::CANCEL);
        self::el($doc, $e, 'xDesc', 'Cancelamento de NFS-e');
        self::el($doc, $e, 'cMotivo', $reasonCode);
        self::el($doc, $e, 'xMotivo', mb_substr($reason, 0, 255));

        return ['xml' => (string) $doc->saveXML(), 'id' => $id];
    }

    private static function el(DOMDocument $doc, DOMElement $parent, string $name, ?string $value = null): DOMElement
    {
        $e = $doc->createElementNS(DpsBuilder::NS, $name);
        if ($value !== null) {
            $e->appendChild($doc->createTextNode($value));
        }
        $parent->appendChild($e);

        return $e;
    }
}
