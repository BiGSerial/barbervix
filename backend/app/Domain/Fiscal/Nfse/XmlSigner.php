<?php

namespace App\Domain\Fiscal\Nfse;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/**
 * Assinatura XMLDSig "enveloped" do elemento com atributo Id (infDPS, infPedReg), como no Manual
 * Integrado da NFS-e Nacional: Reference URI="#Id", transforms enveloped-signature + C14N,
 * KeyInfo/X509Data/X509Certificate, Signature como irmã do elemento assinado.
 * Canonicalização pela libxml (DOMNode::C14N); nada de canonicalização feita à mão.
 */
final class XmlSigner
{
    public const DSIG = 'http://www.w3.org/2000/09/xmldsig#';

    private const PROFILES = [
        // Manual Integrado SNNFSe (gov.br): C14N inclusiva, RSA-SHA1, SHA1
        'manual' => ['c14n' => 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315', 'exclusive' => false,
            'sig' => 'http://www.w3.org/2000/09/xmldsig#rsa-sha1', 'digest' => 'http://www.w3.org/2000/09/xmldsig#sha1', 'hash' => 'sha1', 'openssl' => OPENSSL_ALGO_SHA1],
        // alternativa usada por emissores recentes; só com confirmação na homologação
        'sha256' => ['c14n' => 'http://www.w3.org/2001/10/xml-exc-c14n#', 'exclusive' => true,
            'sig' => 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256', 'digest' => 'http://www.w3.org/2001/04/xmlenc#sha256', 'hash' => 'sha256', 'openssl' => OPENSSL_ALGO_SHA256],
    ];

    private const ENVELOPED = 'http://www.w3.org/2000/09/xmldsig#enveloped-signature';

    /** Assina e devolve o XML final (os bytes que serão transmitidos). */
    public static function sign(string $xml, string $tag, string $certPem, string $keyPem, ?string $profile = null): string
    {
        $p = self::PROFILES[$profile ?? (string) config('fiscal.nfse.signature_profile', 'manual')] ?? throw new RuntimeException('signature_profile');
        $doc = SafeXml::load($xml);
        $target = $doc->getElementsByTagNameNS('*', $tag)->item(0);
        if (! $target instanceof DOMElement || ! $target->hasAttribute('Id')) {
            throw new RuntimeException('signature_target');
        }
        $id = $target->getAttribute('Id');
        $parent = $target->parentNode;
        if (! $parent instanceof DOMElement) {
            throw new RuntimeException('signature_target');
        }
        $digest = base64_encode(hash($p['hash'], self::c14n($target, $p['exclusive']), true));

        $sig = $doc->createElementNS(self::DSIG, 'Signature');
        $info = $sig->appendChild($doc->createElementNS(self::DSIG, 'SignedInfo'));
        self::child($doc, $info, 'CanonicalizationMethod')->setAttribute('Algorithm', $p['c14n']);
        self::child($doc, $info, 'SignatureMethod')->setAttribute('Algorithm', $p['sig']);
        $ref = self::child($doc, $info, 'Reference');
        $ref->setAttribute('URI', '#'.$id);
        $transforms = self::child($doc, $ref, 'Transforms');
        self::child($doc, $transforms, 'Transform')->setAttribute('Algorithm', self::ENVELOPED);
        self::child($doc, $transforms, 'Transform')->setAttribute('Algorithm', $p['c14n']);
        self::child($doc, $ref, 'DigestMethod')->setAttribute('Algorithm', $p['digest']);
        self::child($doc, $ref, 'DigestValue', $digest);
        $parent->appendChild($sig);

        $signature = '';
        if (! openssl_sign(self::c14n($info, $p['exclusive']), $signature, $keyPem, $p['openssl'])) {
            throw new RuntimeException('signature_failed');
        }
        self::child($doc, $sig, 'SignatureValue', base64_encode($signature));
        $x509 = self::child($doc, self::child($doc, $sig, 'KeyInfo'), 'X509Data');
        $body = (string) preg_replace('/-----(BEGIN|END) CERTIFICATE-----|\s+/', '', $certPem);
        self::child($doc, $x509, 'X509Certificate', $body);

        return (string) $doc->saveXML();
    }

    /**
     * Confere a assinatura do elemento referenciado (digest e valor), com o certificado do KeyInfo.
     *
     * @return array{valid: bool, certificate: string|null, reason: string|null}
     */
    public static function verify(string $xml, ?string $signatureParentTag = null): array
    {
        $doc = SafeXml::load($xml);
        $xp = self::xpath($doc);
        $sig = null;
        foreach (self::all($xp, '//ds:Signature') as $candidate) {
            $parent = $candidate->parentNode;
            if (($signatureParentTag === null || ($parent instanceof DOMElement && $parent->localName === $signatureParentTag))) {
                $sig = $candidate;
                break;
            }
        }
        if ($sig === null) {
            return ['valid' => false, 'certificate' => null, 'reason' => 'sem assinatura'];
        }
        $alg = fn (string $path) => self::one($xp, $path, $sig)?->getAttribute('Algorithm');
        $c14nAlg = $alg('ds:SignedInfo/ds:CanonicalizationMethod');
        $sigAlg = $alg('ds:SignedInfo/ds:SignatureMethod');
        $digestAlg = $alg('ds:SignedInfo/ds:Reference/ds:DigestMethod');
        $uri = (string) self::one($xp, 'ds:SignedInfo/ds:Reference', $sig)?->getAttribute('URI');
        $profile = null;
        foreach (self::PROFILES as $p) {
            if ($p['sig'] === $sigAlg && $p['digest'] === $digestAlg) {
                $profile = $p;
            }
        }
        if ($profile === null || ! in_array($c14nAlg, [self::PROFILES['manual']['c14n'], self::PROFILES['sha256']['c14n']], true) || ! str_starts_with($uri, '#')) {
            return ['valid' => false, 'certificate' => null, 'reason' => 'algoritmo não aceito'];
        }
        $exclusive = $c14nAlg === self::PROFILES['sha256']['c14n'];
        $cert = trim((string) self::one($xp, 'ds:KeyInfo/ds:X509Data/ds:X509Certificate', $sig)?->textContent);
        $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split($cert, 64, "\n")."-----END CERTIFICATE-----\n";

        // digest: elemento referenciado, sem a própria assinatura (transform enveloped)
        $copy = SafeXml::load((string) $doc->saveXML());
        $cxp = self::xpath($copy);
        $id = self::attr(substr($uri, 1));
        $target = self::one($cxp, '//*[@Id="'.$id.'" or @id="'.$id.'"]');
        if ($target === null) {
            return ['valid' => false, 'certificate' => $pem, 'reason' => 'referência não encontrada'];
        }
        foreach (self::all($cxp, './/ds:Signature', $target) as $inner) {
            $inner->parentNode?->removeChild($inner);
        }
        $digest = base64_encode(hash($profile['hash'], self::c14n($target, $exclusive), true));
        if (! hash_equals(trim((string) self::one($xp, 'ds:SignedInfo/ds:Reference/ds:DigestValue', $sig)?->textContent), $digest)) {
            return ['valid' => false, 'certificate' => $pem, 'reason' => 'conteúdo alterado depois da assinatura'];
        }
        $signedInfo = self::one($xp, 'ds:SignedInfo', $sig);
        $value = base64_decode(trim((string) self::one($xp, 'ds:SignatureValue', $sig)?->textContent), true);
        $key = openssl_pkey_get_public($pem);
        if ($signedInfo === null || $value === false || $key === false) {
            return ['valid' => false, 'certificate' => $pem, 'reason' => 'assinatura ilegível'];
        }
        $ok = openssl_verify(self::c14n($signedInfo, $exclusive), $value, $key, $profile['openssl']) === 1;

        return ['valid' => $ok, 'certificate' => $pem, 'reason' => $ok ? null : 'valor da assinatura não confere'];
    }

    private static function xpath(DOMDocument $doc): DOMXPath
    {
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('ds', self::DSIG);

        return $xp;
    }

    private static function one(DOMXPath $xp, string $path, ?\DOMNode $context = null): ?DOMElement
    {
        $list = $xp->query($path, $context);
        $node = $list === false ? null : $list->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    /** @return list<DOMElement> */
    private static function all(DOMXPath $xp, string $path, ?\DOMNode $context = null): array
    {
        $list = $xp->query($path, $context);
        $out = [];
        foreach ($list === false ? [] : $list as $n) {
            if ($n instanceof DOMElement) {
                $out[] = $n;
            }
        }

        return $out;
    }

    private static function c14n(DOMElement $node, bool $exclusive): string
    {
        $out = $node->C14N($exclusive, false);
        if ($out === false) {
            throw new RuntimeException('c14n_failed');
        }

        return $out;
    }

    private static function child(DOMDocument $doc, \DOMNode $parent, string $name, ?string $text = null): DOMElement
    {
        $el = $doc->createElementNS(self::DSIG, $name);
        if ($text !== null) {
            $el->appendChild($doc->createTextNode($text));
        }
        $parent->appendChild($el);

        return $el;
    }

    private static function attr(string $v): string
    {
        return (string) preg_replace('/[^A-Za-z0-9]/', '', $v);
    }
}
