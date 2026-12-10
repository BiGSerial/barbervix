<?php

namespace App\Domain\Fiscal\Nfse;

use App\Models\FiscalEntity;
use App\Models\NfseProfile;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;

/**
 * Monta a DPS (XML) na ordem do XSD 1.02 (TCDPS/TCInfDPS). Só campos que o esquema define; a
 * escolha dos códigos vem do perfil configurado pelo contador. Tomador só quando identificado na
 * comanda (CPF/CNPJ e nome; opcional no esquema). Substituição (grupo subst) quando a DPS substitui
 * uma NFS-e. IBS/CBS (grupo IBSCBS) só com CST e cClassTrib definidos pelo contador no perfil: nenhum
 * código é presumido. A assinatura é feita depois (XmlSigner), sobre o XML validado.
 */
final class DpsBuilder
{
    public const NS = 'http://www.sped.fazenda.gov.br/nfse';

    /**
     * @param  array{service_cents: int, discount_cents: int, description: string, competence: string, issued_at: CarbonImmutable, taker?: array{type: string, tax_id: string, name: string}|null, replaces?: array{access_key: string, reason_code: string, reason: string|null}|null}  $data
     * @return array{xml: string, dps_id: string}
     */
    public static function build(FiscalEntity $entity, NfseProfile $profile, string $series, int $number, array $data): array
    {
        $cnpj = strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $entity->cnpj));
        $cMun = (string) $entity->city_ibge;
        $dpsId = 'DPS'.$cMun.'2'.$cnpj.str_pad($series, 5, '0', STR_PAD_LEFT).str_pad((string) $number, 15, '0', STR_PAD_LEFT);

        $doc = new DOMDocument('1.0', 'UTF-8');
        $root = $doc->createElementNS(self::NS, 'DPS');
        $root->setAttribute('versao', (string) config('fiscal.nfse.schema_version'));
        $doc->appendChild($root);
        $inf = self::el($doc, $root, 'infDPS');
        $inf->setAttribute('Id', $dpsId);
        self::el($doc, $inf, 'tpAmb', $profile->environment === 'production' ? '1' : '2');
        self::el($doc, $inf, 'dhEmi', $data['issued_at']->format('Y-m-d\TH:i:sP'));
        self::el($doc, $inf, 'verAplic', (string) config('fiscal.nfse.app_version'));
        self::el($doc, $inf, 'serie', $series);
        self::el($doc, $inf, 'nDPS', (string) $number);
        self::el($doc, $inf, 'dCompet', $data['competence']);
        self::el($doc, $inf, 'tpEmit', '1'); // prestador
        self::el($doc, $inf, 'finNFSe', '0'); // NFS-e regular (único valor do esquema 1.02)
        self::el($doc, $inf, 'cLocEmi', $cMun);
        $replaces = $data['replaces'] ?? null;
        if ($replaces !== null) {
            $sub = self::el($doc, $inf, 'subst');
            self::el($doc, $sub, 'chSubstda', $replaces['access_key']);
            self::el($doc, $sub, 'cMotivo', $replaces['reason_code']);
            if ($replaces['reason'] !== null && $replaces['reason'] !== '') {
                self::el($doc, $sub, 'xMotivo', mb_substr($replaces['reason'], 0, 255));
            }
        }
        $prest = self::el($doc, $inf, 'prest');
        self::el($doc, $prest, 'CNPJ', $cnpj);
        if ($entity->municipal_registration !== null && $entity->municipal_registration !== '') {
            self::el($doc, $prest, 'IM', mb_substr($entity->municipal_registration, 0, 15));
        }
        $reg = self::el($doc, $prest, 'regTrib');
        self::el($doc, $reg, 'opSimpNac', (string) $profile->op_simp_nac);
        if ($profile->op_simp_nac === '3' && $profile->reg_ap_trib_sn !== null) {
            self::el($doc, $reg, 'regApTribSN', $profile->reg_ap_trib_sn);
        }
        self::el($doc, $reg, 'regEspTrib', $profile->reg_esp_trib);
        $taker = $data['taker'] ?? null;
        if ($taker !== null) {
            $toma = self::el($doc, $inf, 'toma');
            self::el($doc, $toma, $taker['type'] === 'cnpj' ? 'CNPJ' : 'CPF', $taker['tax_id']);
            self::el($doc, $toma, 'xNome', mb_substr($taker['name'], 0, 300));
        }
        self::el($doc, $inf, 'indDest', '0');
        $serv = self::el($doc, $inf, 'serv');
        $loc = self::el($doc, $serv, 'locPrest');
        self::el($doc, $loc, 'cLocPrestacao', $cMun);
        $c = self::el($doc, $serv, 'cServ');
        self::el($doc, $c, 'cTribNac', (string) $profile->national_service_code);
        if ($profile->municipal_service_code !== null) {
            self::el($doc, $c, 'cTribMun', $profile->municipal_service_code);
        }
        self::el($doc, $c, 'xDescServ', mb_substr($data['description'], 0, 2000));
        $val = self::el($doc, $inf, 'valores');
        $vsp = self::el($doc, $val, 'vServPrest');
        self::el($doc, $vsp, 'vServ', self::money($data['service_cents']));
        if ($data['discount_cents'] > 0) {
            $desc = self::el($doc, $val, 'vDescCondIncond');
            self::el($doc, $desc, 'vDescIncond', self::money($data['discount_cents']));
        }
        $trib = self::el($doc, $val, 'trib');
        $mun = self::el($doc, $trib, 'tribMun');
        self::el($doc, $mun, 'tribISSQN', $profile->trib_issqn);
        self::el($doc, $mun, 'tpRetISSQN', $profile->ret_issqn);
        if ($profile->iss_rate_bp !== null) {
            self::el($doc, $mun, 'pAliq', number_format($profile->iss_rate_bp / 100, 2, '.', ''));
        }
        $tot = self::el($doc, $trib, 'totTrib');
        self::el($doc, $tot, 'indTotTrib', '0'); // não informar estimativa (Decreto 8.264/2014, conforme o XSD)
        if ($profile->ibscbs_cst !== null && $profile->ibscbs_class_trib !== null) {
            $ibs = self::el($doc, $inf, 'IBSCBS');
            if ($profile->ibscbs_ind_final !== null) {
                self::el($doc, $ibs, 'indFinal', $profile->ibscbs_ind_final);
            }
            if ($profile->ibscbs_ind_op !== null) {
                self::el($doc, $ibs, 'cIndOp', $profile->ibscbs_ind_op);
            }
            $ibsTrib = self::el($doc, self::el($doc, $ibs, 'valores'), 'trib');
            self::el($doc, $ibsTrib, 'CST', $profile->ibscbs_cst);
            self::el($doc, $ibsTrib, 'cClassTrib', $profile->ibscbs_class_trib);
        }

        return ['xml' => (string) $doc->saveXML(), 'dps_id' => $dpsId];
    }

    /** Centavos → decimal com ponto e duas casas (TSDec15V2), sem float. */
    public static function money(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function el(DOMDocument $doc, DOMElement $parent, string $name, ?string $value = null): DOMElement
    {
        $e = $doc->createElementNS(self::NS, $name);
        if ($value !== null) {
            $e->appendChild($doc->createTextNode($value));
        }
        $parent->appendChild($e);

        return $e;
    }
}
