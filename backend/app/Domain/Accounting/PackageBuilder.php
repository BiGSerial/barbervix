<?php

namespace App\Domain\Accounting;

use App\Domain\Closing\ClosingDataset;
use App\Domain\Reports\DrePdf;
use App\Domain\Reports\ManagementReport;
use App\Models\Document;
use App\Models\Organization;
use App\Models\PeriodClosingVersion;
use App\Support\Export\Csv;
use App\Support\Export\Xlsx;
use App\Support\PrivateStorage;
use Carbon\CarbonImmutable;
use RuntimeException;
use ZipArchive;

/**
 * Monta o pacote do contador (1.31) SÓ a partir dos dados congelados na versão do encerramento
 * (auditoria): nenhuma consulta a dados atuais entra no conteúdo. Gerar de novo a mesma versão dá
 * os mesmos arquivos (exceto a data de geração no PDF e no manifesto).
 *
 * Comprovantes: entram os listados no encerramento, e só se o arquivo guardado ainda tiver o
 * SHA-256 registrado; divergente, descartado ou acima do teto fica listado como omitido.
 * Documentos (CNPJ/CPF) das contrapartes: só com autorização expressa no pedido.
 */
final class PackageBuilder
{
    /** Teto para comprovantes dentro do ZIP; o que passar fica listado como omitido. */
    public const MAX_DOCUMENT_BYTES = 200 * 1024 * 1024;

    /**
     * @param  array<string, mixed>  $data  dados congelados (PeriodClosingDataset::payload)
     * @return array{path: string, size: int, sha256: string, manifest: array<string, mixed>}
     */
    public static function build(Organization $org, PeriodClosingVersion $version, array $data, string $exportId, bool $withDocuments = false): array
    {
        $scope = $data['scope'];
        $month = (string) $scope['competence'];
        $monthLabel = CarbonImmutable::parse($month.'-01')->format('m/Y');
        $unitNames = implode(', ', array_map(fn ($u) => (string) $u['name'], $scope['units']));
        $entity = $scope['fiscal_entity'];
        $parties = (array) ($data['counterparties'] ?? []);

        $sheets = [];
        foreach ((array) $data['sheets'] as $name => $rows) {
            $sheets[(string) $name] = array_map(fn (array $row) => self::resolveRow($row, $parties, $withDocuments), $rows);
        }

        // comprovantes congelados, conferidos pelo SHA-256
        $included = [];
        $omitted = [];
        $budget = self::MAX_DOCUMENT_BYTES;
        $sheets['Documentos'] = [['Arquivo no pacote', 'Tipo', 'Título', 'Vínculo', 'SHA-256', 'Tamanho (bytes)']];
        $disk = PrivateStorage::disk();
        foreach ((array) $data['documents'] as $i => $frozen) {
            $name = sprintf('comprovantes/%03d-%s-%s.%s', $i + 1, $frozen['kind'], mb_substr(preg_replace('/[^\p{L}\p{N}._-]+/u', '-', (string) $frozen['title']) ?? 'documento', 0, 60), $frozen['extension']);
            $doc = Document::query()->whereKey($frozen['id'])->first();
            $reason = null;
            $bytes = null;
            if ($doc === null || $doc->purged_at !== null || ! $disk->exists($doc->path)) {
                $reason = 'arquivo descartado pela retenção ou indisponível';
            } elseif ((int) $frozen['size_bytes'] > $budget) {
                $reason = 'tamanho total do pacote excedido';
            } else {
                $bytes = (string) $disk->get($doc->path);
                if (! hash_equals((string) $frozen['sha256'], hash('sha256', $bytes))) {
                    $reason = 'conteúdo diferente do registrado no encerramento';
                    $bytes = null;
                }
            }
            if ($bytes !== null) {
                $budget -= strlen($bytes);
                $included[$name] = $bytes;
            } else {
                $omitted[] = ['title' => $frozen['title'], 'sha256' => $frozen['sha256'], 'reason' => $reason];
            }
            $sheets['Documentos'][] = [$bytes !== null ? $name : '(omitido)', (string) $frozen['kind_label'], (string) $frozen['title'], (string) $frozen['attachable_type'], (string) $frozen['sha256'], (string) $frozen['size_bytes']];
        }

        $files = [];
        $files['dre.pdf'] = DrePdf::renderLines($monthLabel, $data['dre'], $data['outside_result'], $data['warnings'], $org->publicName(), $unitNames, (string) $scope['timezone']);
        $slug = fn (string $n) => (string) preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $n) ?: $n));
        foreach ($sheets as $name => $rows) {
            $files['planilhas/'.trim($slug($name), '-').'.csv'] = Csv::make(array_merge($rows, [[], [ManagementReport::DISCLAIMER]]));
        }
        $tmp = (string) tempnam(sys_get_temp_dir(), 'bvx');
        Xlsx::write($tmp, $sheets);
        $files['planilhas/pacote-'.$month.'.xlsx'] = (string) file_get_contents($tmp);
        @unlink($tmp);
        $files['encerramento-v'.$version->version.'.json'] = (string) json_encode(['sha256' => $version->sha256, 'snapshot' => $version->snapshot], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $files['LEIA-ME.txt'] = implode("\r\n", [
            'Pacote do contador — BarberVix',
            'Empresa: '.$scope['label'].($entity !== null ? ' — CNPJ '.$entity['cnpj'] : ''),
            'Competência: '.$monthLabel.' — versão do encerramento: '.$version->version.' (SHA-256 '.$version->sha256.')',
            'Unidades: '.$unitNames,
            '',
            'Os dados são os congelados no encerramento desta versão: mudanças feitas depois (pagamentos, cadastros, unidades) não aparecem aqui.',
            'Conteúdo: dre.pdf; planilhas/*.csv (UTF-8 com BOM, separador ";", vírgula decimal); planilhas/pacote-'.$month.'.xlsx (as mesmas abas);',
            'comprovantes/ (arquivos anexados no mês, conferidos pelo SHA-256); encerramento-v'.$version->version.'.json (fotografia do mês); manifesto.json (SHA-256 de cada arquivo).',
            '',
            ManagementReport::DISCLAIMER.' Valores em reais.',
            $withDocuments ? 'CPF/CNPJ das contrapartes incluídos por autorização expressa de quem pediu o pacote (registrada na auditoria).'
                : 'Contrapartes aparecem só pelo nome (CPF/CNPJ não incluídos neste pacote).',
            'Layouts de importação de sistemas contábeis (Domínio, Alterdata, Fortes, Contmatic) ainda não são gerados.',
        ])."\r\n";

        $manifestFiles = [];
        foreach ($files as $name => $content) {
            $manifestFiles[] = ['path' => $name, 'sha256' => hash('sha256', $content), 'bytes' => strlen($content)];
        }
        foreach ($included as $name => $content) {
            $manifestFiles[] = ['path' => $name, 'sha256' => hash('sha256', $content), 'bytes' => strlen($content)];
        }
        $manifest = [
            'schema' => 'barbervix.accounting_package.v2', 'export_id' => $exportId, 'generated_at' => CarbonImmutable::now()->toIso8601String(),
            'scope' => ['fiscal_entity' => $entity !== null ? ['name' => $entity['name'], 'cnpj' => $entity['cnpj']] : null,
                'competence' => $month, 'units' => array_map(fn ($u) => (string) $u['name'], $scope['units'])],
            'closing' => ['version' => $version->version, 'sha256' => $version->sha256, 'dataset_sha256' => $version->snapshot['dataset_sha256'] ?? null],
            'counterparty_documents' => $withDocuments ? 'included' : 'omitted',
            'files' => $manifestFiles, 'omitted_documents' => $omitted,
        ];

        $relative = 'exports/'.$org->id.'/'.$exportId.'.zip';
        $full = (string) tempnam(sys_get_temp_dir(), 'bvx-zip-');
        try {
            $zip = new ZipArchive;
            if ($zip->open($full, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('zip_open');
            }
            foreach ($files + $included as $name => $content) {
                $zip->addFromString($name, $content);
            }
            $zip->addFromString('manifesto.json', (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            if (! $zip->close()) {
                throw new RuntimeException('zip_close_failed');
            }
            self::verify($full, $manifest);
            $stream = fopen($full, 'rb');
            if ($stream === false) {
                throw new RuntimeException('zip_unreadable');
            }
            try {
                PrivateStorage::put($relative, $stream);
            } finally {
                fclose($stream);
            }

            return ['path' => $relative, 'size' => (int) filesize($full), 'sha256' => (string) hash_file('sha256', $full), 'manifest' => $manifest];
        } finally {
            @unlink($full);
        }
    }

    /**
     * Relê o ZIP gravado e confere cada arquivo com o manifesto (integridade antes de liberar).
     *
     * @param  array<string, mixed>  $manifest
     */
    public static function verify(string $path, array $manifest): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('zip_unreadable');
        }
        try {
            if ($zip->numFiles !== count($manifest['files']) + 1) {
                throw new RuntimeException('zip_manifest_mismatch');
            }
            foreach ($manifest['files'] as $f) {
                $content = $zip->getFromName($f['path']);
                if ($content === false || ! hash_equals($f['sha256'], hash('sha256', $content))) {
                    throw new RuntimeException('zip_manifest_mismatch');
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Troca o marcador de contraparte pelo documento (com autorização) ou o remove.
     *
     * @param  array<int, string>  $row  linha de planilha vinda do JSON congelado
     * @param  array<string, array<string, mixed>>  $parties
     * @return list<string>
     */
    private static function resolveRow(array $row, array $parties, bool $withDocuments): array
    {
        $row = array_values($row);
        $last = end($row);
        if (! is_string($last) || ! str_starts_with($last, ClosingDataset::CP)) {
            return $row;
        }
        array_pop($row);
        if (! $withDocuments) {
            return $row;
        }
        $id = substr($last, strlen(ClosingDataset::CP));
        $row[] = $id === 'header' ? 'CPF/CNPJ da contraparte' : (string) ($parties[$id]['tax_id'] ?? '');

        return $row;
    }
}
