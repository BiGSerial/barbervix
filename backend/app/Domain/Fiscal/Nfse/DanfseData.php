<?php

namespace App\Domain\Fiscal\Nfse;

use DOMDocument;
use DOMXPath;
use RuntimeException;

/**
 * Dados do DANFSe (NT 008 v1.0) lidos exclusivamente do XML autorizado: nada é completado com o
 * cadastro do BarberVix. Campo vazio sai "-". Os rótulos de códigos vêm das anotações do XSD 1.02.
 */
final class DanfseData
{
    private const TP_EMIT = ['1' => 'Prestador', '2' => 'Tomador', '3' => 'Intermediário'];

    private const C_STAT = ['100' => 'NFS-e Gerada', '102' => 'NFS-e de Decisão Judicial', '103' => 'NFS-e Avulsa', '107' => 'NFS-e MEI'];

    private const AMB_GER = ['1' => 'Prefeitura', '2' => 'Sistema Nacional da NFS-e'];

    private const TP_AMB = ['1' => 'Produção', '2' => 'Homologação'];

    private const TRIB_ISSQN = ['1' => 'Operação tributável', '2' => 'Imunidade', '3' => 'Exportação de serviço', '4' => 'Não incidência'];

    private const RET_ISSQN = ['1' => 'Não retido', '2' => 'Retido pelo tomador', '3' => 'Retido pelo intermediário'];

    private const OP_SIMP_NAC = ['1' => 'Não optante', '2' => 'Optante - MEI', '3' => 'Optante - ME/EPP'];

    private DOMXPath $xp;

    private function __construct(DOMDocument $doc)
    {
        $this->xp = new DOMXPath($doc);
    }

    /** @return array<string, mixed> */
    public static function fromXml(string $xml): array
    {
        $doc = SafeXml::load($xml);
        $self = new self($doc);
        $id = $self->attr('//*[local-name()="infNFSe"]', 'Id');
        if (! str_starts_with($id, 'NFS')) {
            throw new RuntimeException('not_nfse');
        }
        $i = '//*[local-name()="infNFSe"]';
        $d = '//*[local-name()="infDPS"]';
        $tpAmb = $self->v("$d/*[local-name()='tpAmb']");
        $toma = $self->party("$d/*[local-name()='toma']");
        $dest = $self->party("$d/*[local-name()='dest']");
        $interm = $self->party("$d/*[local-name()='interm']");
        $competence = $self->raw("$d/*[local-name()='dCompet']");
        $tot = "$d/*[local-name()='valores']/*[local-name()='trib']/*[local-name()='totTrib']";
        $info = array_values(array_filter([
            $self->raw("$i/*[local-name()='xOutInf']"),
            $self->raw("$d/*[local-name()='serv']/*[local-name()='infoCompl']/*[local-name()='xInfComp']"),
            'Totais Aproximados dos Tributos cfe. Lei nº 12.741/2012: '.$self->approxTaxes($tot),
            ($s = $self->raw("$d/*[local-name()='subst']/*[local-name()='chSubstda']")) !== null ? 'NFS-e Subst.: '.$s : null,
        ]));
        $tribIss = $self->raw("$d//*[local-name()='tribMun']/*[local-name()='tribISSQN']");

        return [
            'homologation' => $tpAmb === '2',
            'header' => ['municipality' => $self->v("$i/*[local-name()='xLocEmi']"), 'amb_ger' => self::label(self::AMB_GER, $self->raw("$i/*[local-name()='ambGer']")),
                'tp_amb' => self::label(self::TP_AMB, $tpAmb)],
            'key' => substr($id, 3),
            'id' => [
                'number' => $self->v("$i/*[local-name()='nNFSe']"), 'competence' => self::date($competence), 'processed_at' => self::dateTime($self->raw("$i/*[local-name()='dhProc']")),
                'dps_number' => $self->v("$d/*[local-name()='nDPS']"), 'series' => $self->v("$d/*[local-name()='serie']"), 'issued_at' => self::dateTime($self->raw("$d/*[local-name()='dhEmi']")),
                'emitter_type' => self::label(self::TP_EMIT, $self->raw("$d/*[local-name()='tpEmit']")), 'status' => self::label(self::C_STAT, $self->raw("$i/*[local-name()='cStat']")),
                'purpose' => $self->raw("$d/*[local-name()='finNFSe']") === '0' ? 'NFS-e regular' : $self->v("$d/*[local-name()='finNFSe']"),
            ],
            'emitter' => $self->party("$i/*[local-name()='emit']", 'enderNac') + [
                'simples' => self::label(self::OP_SIMP_NAC, $self->raw("$d/*[local-name()='prest']/*[local-name()='regTrib']/*[local-name()='opSimpNac']")),
            ],
            'taker' => $toma,
            'recipient' => $dest,
            'recipient_is_taker' => $dest === null && $self->raw("$d/*[local-name()='indDest']") === '0',
            'intermediary' => $interm,
            'service' => [
                'national_code' => trim($self->v("$d//*[local-name()='cServ']/*[local-name()='cTribNac']").' - '.$self->v("$i/*[local-name()='xTribNac']"), ' -') ?: '-',
                'municipal_code' => trim(($self->raw("$d//*[local-name()='cServ']/*[local-name()='cTribMun']") ?? '').' - '.($self->raw("$i/*[local-name()='xTribMun']") ?? ''), ' -') ?: '-',
                'nbs' => $self->v("$d//*[local-name()='cServ']/*[local-name()='cNBS']"), 'place' => $self->v("$i/*[local-name()='xLocPrestacao']"),
                'description' => $self->v("$d//*[local-name()='cServ']/*[local-name()='xDescServ']"),
            ],
            'issqn_applicable' => $tribIss !== '4',
            'issqn' => [
                'taxation' => self::label(self::TRIB_ISSQN, $tribIss), 'incidence' => $self->v("$i/*[local-name()='xLocIncid']"),
                'retention' => self::label(self::RET_ISSQN, $self->raw("$d//*[local-name()='tribMun']/*[local-name()='tpRetISSQN']")),
                'service_value' => self::money($self->raw("$d/*[local-name()='valores']/*[local-name()='vServPrest']/*[local-name()='vServ']")),
                'base' => self::money($self->raw("$i/*[local-name()='valores']/*[local-name()='vBC']")), 'rate' => self::percent($self->raw("$i/*[local-name()='valores']/*[local-name()='pAliqAplic']")),
                'value' => self::money($self->raw("$i/*[local-name()='valores']/*[local-name()='vISSQN']")),
            ],
            'federal' => [
                'show_pis_cofins' => $competence !== null && $competence < '2027-01-01',
                'irrf' => self::money($self->raw("$d//*[local-name()='tribFed']/*[local-name()='vRetIRRF']")),
                'csll' => self::money($self->raw("$d//*[local-name()='tribFed']/*[local-name()='vRetCSLL']")),
                'cp' => self::money($self->raw("$d//*[local-name()='tribFed']/*[local-name()='vRetCP']")),
                'pis' => self::money($self->raw("$d//*[local-name()='piscofins']/*[local-name()='vPis']")),
                'cofins' => self::money($self->raw("$d//*[local-name()='piscofins']/*[local-name()='vCofins']")),
            ],
            'ibscbs' => [
                'present' => $self->raw("$i/*[local-name()='IBSCBS']/*[local-name()='totCIBS']/*[local-name()='vTotNF']") !== null || $self->raw("$d/*[local-name()='IBSCBS']//*[local-name()='CST']") !== null,
                'cst' => $self->v("$d/*[local-name()='IBSCBS']//*[local-name()='CST']"), 'class' => $self->v("$d/*[local-name()='IBSCBS']//*[local-name()='cClassTrib']"),
                'place' => $self->v("$i/*[local-name()='IBSCBS']/*[local-name()='xLocalidadeIncid']"),
                'base' => self::money($self->raw("$i/*[local-name()='IBSCBS']/*[local-name()='valores']/*[local-name()='vBC']")),
                'ibs' => self::money($self->raw("$i/*[local-name()='IBSCBS']//*[local-name()='gIBS']/*[local-name()='vIBSTot']")),
                'cbs' => self::money($self->raw("$i/*[local-name()='IBSCBS']//*[local-name()='gCBS']/*[local-name()='vCBS']")),
            ],
            'totals' => [
                'service' => self::money($self->raw("$d/*[local-name()='valores']/*[local-name()='vServPrest']/*[local-name()='vServ']")),
                'unconditional' => self::money($self->raw("$d//*[local-name()='vDescCondIncond']/*[local-name()='vDescIncond']")),
                'conditional' => self::money($self->raw("$d//*[local-name()='vDescCondIncond']/*[local-name()='vDescCond']")),
                'withheld' => self::money($self->raw("$i/*[local-name()='valores']/*[local-name()='vTotalRet']")),
                'net' => self::money($self->raw("$i/*[local-name()='valores']/*[local-name()='vLiq']")),
                'net_with_ibscbs' => self::money($self->raw("$i/*[local-name()='IBSCBS']/*[local-name()='totCIBS']/*[local-name()='vTotNF']")),
            ],
            'info' => implode(' | ', $info),
        ];
    }

    /** @return array<string, string>|null */
    private function party(string $path, string $address = 'end'): ?array
    {
        if ($this->node($path) === null) {
            return null;
        }
        $doc = $this->raw("$path/*[local-name()='CNPJ']") ?? $this->raw("$path/*[local-name()='CPF']") ?? $this->raw("$path/*[local-name()='NIF']");
        $a = "$path/*[local-name()='$address']";
        $nac = $address === 'end' ? "$a/*[local-name()='endNac']" : $a;
        $street = implode(', ', array_filter([$this->raw("$a/*[local-name()='xLgr']"), $this->raw("$a/*[local-name()='nro']"), $this->raw("$a/*[local-name()='xCpl']"), $this->raw("$a/*[local-name()='xBairro']")]));

        return [
            'document' => self::taxId($doc), 'municipal_registration' => $this->v("$path/*[local-name()='IM']"), 'name' => $this->v("$path/*[local-name()='xNome']"),
            'address' => $street !== '' ? $street : '-', 'city' => $this->v("$nac/*[local-name()='cMun']"), 'zip' => $this->v("$nac/*[local-name()='CEP']"),
            'phone' => $this->v("$path/*[local-name()='fone']"), 'email' => $this->v("$path/*[local-name()='email']"),
        ];
    }

    private function approxTaxes(string $tot): string
    {
        $value = fn (string $k, string $p) => ($v = $this->raw("$tot//*[local-name()='$k']")) !== null ? 'R$ '.self::money($v) : (($q = $this->raw("$tot//*[local-name()='$p']")) !== null ? self::percent($q) : '-');

        return 'Federais: '.$value('vTotTribFed', 'pTotTribFed').' ; Estaduais: '.$value('vTotTribEst', 'pTotTribEst').' ; Municipais: '.$value('vTotTribMun', 'pTotTribMun');
    }

    private function node(string $path): ?\DOMNode
    {
        $list = $this->xp->query($path);

        $node = $list === false ? null : $list->item(0);

        return $node instanceof \DOMNode ? $node : null;
    }

    private function raw(string $path): ?string
    {
        $n = $this->node($path);
        $t = $n === null ? null : trim((string) $n->textContent);

        return $t === '' ? null : $t;
    }

    private function v(string $path): string
    {
        return $this->raw($path) ?? '-';
    }

    private function attr(string $path, string $name): string
    {
        $n = $this->node($path);

        return $n instanceof \DOMElement ? $n->getAttribute($name) : '';
    }

    /** @param  array<int|string, string>  $map chaves numéricas viram int no PHP */
    private static function label(array $map, ?string $code): string
    {
        return $code === null ? '-' : ($map[$code] ?? $code);
    }

    private static function money(?string $v): string
    {
        if ($v === null || ! is_numeric($v)) {
            return '-';
        }
        [$int, $dec] = array_pad(explode('.', $v, 2), 2, '0');

        return number_format((int) $int, 0, ',', '.').','.str_pad(substr($dec, 0, 2), 2, '0');
    }

    private static function percent(?string $v): string
    {
        return $v === null ? '-' : str_replace('.', ',', $v).'%';
    }

    private static function date(?string $v): string
    {
        return $v !== null && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m) ? "$m[3]/$m[2]/$m[1]" : '-';
    }

    private static function dateTime(?string $v): string
    {
        return $v !== null && preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}:\d{2}:\d{2})/', $v, $m) ? "$m[3]/$m[2]/$m[1] $m[4]" : '-';
    }

    private static function taxId(?string $v): string
    {
        return match (true) {
            $v === null => '-',
            strlen($v) === 14 => substr($v, 0, 2).'.'.substr($v, 2, 3).'.'.substr($v, 5, 3).'/'.substr($v, 8, 4).'-'.substr($v, 12),
            strlen($v) === 11 => substr($v, 0, 3).'.'.substr($v, 3, 3).'.'.substr($v, 6, 3).'-'.substr($v, 9),
            default => $v,
        };
    }
}
