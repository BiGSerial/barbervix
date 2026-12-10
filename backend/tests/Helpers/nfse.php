<?php

use App\Domain\Fiscal\Nfse\SafeXml;
use App\Domain\Fiscal\Nfse\XmlSigner;

/**
 * Certificados e respostas de teste da NFS-e: gerados localmente (autoassinados, com a extensão
 * OtherName ICP-Brasil do CNPJ). Não são ICP-Brasil e não servem para o Sistema Nacional.
 *
 * @param  array{ca?: bool, oid?: bool, usage?: string}  $opt
 * @return array{pfx: string, password: string, cert: string, key: string}
 */
function nfseTestCertificate(string $cnpj = '11222333000181', array $opt = []): array
{
    static $cache = [];
    $id = $cnpj.json_encode($opt);
    if (isset($cache[$id])) {
        return $cache[$id];
    }
    $dir = sys_get_temp_dir().'/bvcert-'.getmypid();
    @mkdir($dir, 0700);
    $cnf = $dir.'/'.md5($id).'.cnf';
    $san = ($opt['oid'] ?? true) ? "subjectAltName=otherName:2.16.76.1.3.3;OCTETSTRING:$cnpj\n" : '';
    file_put_contents($cnf, "[req]\ndistinguished_name=dn\n[dn]\n[v3]\nbasicConstraints=critical,CA:".(($opt['ca'] ?? false) ? 'TRUE' : 'FALSE')."\n"
        .'keyUsage=critical,'.($opt['usage'] ?? 'digitalSignature,nonRepudiation,keyEncipherment')."\nextendedKeyUsage=clientAuth\n".$san);
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $csr = openssl_csr_new(['commonName' => "EMPRESA TESTE:$cnpj"], $key, ['config' => $cnf, 'digest_alg' => 'sha256']);
    $x509 = openssl_csr_sign($csr, null, $key, 3650, ['config' => $cnf, 'x509_extensions' => 'v3', 'digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
    openssl_x509_export($x509, $certPem);
    openssl_pkey_export($key, $keyPem);
    openssl_pkcs12_export($x509, $pfx, $key, 'senha-teste');
    @unlink($cnf);

    return $cache[$id] = ['pfx' => $pfx, 'password' => 'senha-teste', 'cert' => $certPem, 'key' => $keyPem];
}

/** Chave de acesso no formato do XSD (TSChaveNFSe), sem pretender ser real. */
function nfseTestKey(string $cnpj, int $n = 1): string
{
    return '320530922'.strtoupper($cnpj).str_pad((string) $n, 22, '0', STR_PAD_LEFT).'0000'.'1';
}

/** NFS-e simulada (estrutura do XSD NFSe 1.02) envolvendo a DPS assinada; assinada por certificado de teste. */
function nfseTestAuthorized(string $signedDps, string $key, int $number = 1): string
{
    $dps = preg_replace('/^<\?xml[^>]*>\s*/', '', $signedDps);
    $xml = '<?xml version="1.0" encoding="UTF-8"?><NFSe xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.02"><infNFSe Id="NFS'.$key.'">'
        .'<xLocEmi>Vitória</xLocEmi><xLocPrestacao>Vitória</xLocPrestacao><nNFSe>'.$number.'</nNFSe><cLocIncid>3205309</cLocIncid><xLocIncid>Vitória</xLocIncid>'
        .'<xTribNac>Barbearia (texto de teste)</xTribNac><verAplic>SefinNac-teste</verAplic><ambGer>2</ambGer><tpEmis>1</tpEmis><procEmi>1</procEmi><cStat>100</cStat>'
        .'<dhProc>2027-03-01T10:00:00-03:00</dhProc><nDFSe>'.$number.'</nDFSe>'
        .'<emit><CNPJ>11222333000181</CNPJ><xNome>Barbearia Teste Ltda</xNome><enderNac><xLgr>Rua de Teste</xLgr><nro>1</nro><xBairro>Centro</xBairro><cMun>3205309</cMun><UF>ES</UF><CEP>29000000</CEP></enderNac></emit>'
        .'<valores><vBC>80.00</vBC><pAliqAplic>2.00</pAliqAplic><vISSQN>1.60</vISSQN><vLiq>80.00</vLiq></valores>'
        .$dps.'</infNFSe></NFSe>';
    $gov = nfseTestCertificate('00394460000141');

    return XmlSigner::sign($xml, 'infNFSe', $gov['cert'], $gov['key']);
}

function nfseGz(string $xml): string
{
    return SafeXml::toGzipB64($xml);
}
