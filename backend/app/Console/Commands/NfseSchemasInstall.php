<?php

namespace App\Console\Commands;

use App\Domain\Fiscal\Nfse\NfseSchema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use ZipArchive;

/**
 * Instala os XSD oficiais da NFS-e Nacional (1.02) a partir do pacote publicado no gov.br, conferindo
 * o SHA-256 fixado em config/fiscal.php. Extrai só os arquivos esperados, pelo nome-base.
 */
final class NfseSchemasInstall extends Command
{
    protected $signature = 'barbervix:nfse-schemas {--from= : ZIP oficial já baixado (mesmo hash)}';

    protected $description = 'Instala os esquemas XSD oficiais da NFS-e Nacional, com conferência de SHA-256';

    public function handle(): int
    {
        $expected = (string) config('fiscal.nfse.schema_sha256');
        $from = $this->option('from');
        if (is_string($from) && $from !== '') {
            $bytes = is_file($from) ? (string) file_get_contents($from) : '';
        } else {
            // o portal recusa o agente padrão do Guzzle (403); identifica-se sem dados de quem instala
            $res = Http::timeout(30)->withUserAgent('BarberVix-esquemas-NFSe/1.0')->withOptions(['allow_redirects' => false])->get((string) config('fiscal.nfse.schema_url'));
            $bytes = $res->successful() ? $res->body() : '';
            if (! $res->successful()) {
                $this->error('Download recusado: HTTP '.$res->status().'.');
            }
        }
        if ($bytes === '' || strlen($bytes) > 5 * 1024 * 1024 || ! hash_equals($expected, hash('sha256', $bytes))) {
            $this->error('Pacote ausente ou com SHA-256 diferente do fixado. Nada foi instalado.');

            return self::FAILURE;
        }
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsd');
        file_put_contents($tmp, $bytes);
        $zip = new ZipArchive;
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            $this->error('ZIP ilegível.');

            return self::FAILURE;
        }
        $dir = NfseSchema::path();
        if (! is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $installed = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $base = basename($name);
            $stat = $zip->statIndex($i);
            if (in_array($base, NfseSchema::FILES, true) && $stat !== false && $stat['size'] < 2 * 1024 * 1024) {
                file_put_contents($dir.'/'.$base, (string) $zip->getFromIndex($i));
                $installed++;
            }
        }
        $zip->close();
        @unlink($tmp);
        $this->info("{$installed} esquema(s) instalado(s) em {$dir}.");

        return NfseSchema::installed() ? self::SUCCESS : self::FAILURE;
    }
}
