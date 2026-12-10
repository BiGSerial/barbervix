<?php

namespace App\Domain\Documents;

use App\Exceptions\BusinessRuleException;
use ZipArchive;

/**
 * Quarentena do arquivo enviado (1.27): o tipo é decidido pelo conteúdo (assinatura), não pelo nome
 * nem pelo que o navegador declara. Recusa conteúdo ativo em PDF, DOCTYPE/ENTITY em XML (XXE) e
 * planilhas com macro. Não há antivírus nesta entrega (limitação documentada).
 */
final class FileInspector
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    /** extensão => tipo servido */
    public const TYPES = [
        'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
        'xml' => 'application/xml', 'ofx' => 'application/x-ofx', 'csv' => 'text/csv', 'txt' => 'text/plain',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /** @return array{extension: string, mime: string} */
    public static function inspect(string $path, string $declaredExtension): array
    {
        $size = (int) filesize($path);
        if ($size <= 0) {
            throw self::reject('file_empty', 'Arquivo vazio.');
        }
        if ($size > self::MAX_BYTES) {
            throw self::reject('file_too_large', 'Arquivo maior que 10 MB.');
        }
        $head = (string) file_get_contents($path, false, null, 0, 4096);
        $ext = strtolower($declaredExtension) === 'jpeg' ? 'jpg' : strtolower($declaredExtension);

        $detected = match (true) {
            str_starts_with($head, '%PDF-') => 'pdf',
            str_starts_with($head, "\x89PNG\r\n\x1a\n") => 'png',
            str_starts_with($head, "\xFF\xD8\xFF") => 'jpg',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'webp',
            str_starts_with($head, "PK\x03\x04") => 'zip',
            default => null,
        };
        if ($detected === 'zip') {
            self::checkXlsx($path);
            $detected = 'xlsx';
        }
        if ($detected === null) {
            $detected = self::textKind($path, $head, $ext);
        }
        if ($detected !== $ext && ! ($detected === 'txt' && in_array($ext, ['csv', 'txt'], true))) {
            throw self::reject('file_type_mismatch', 'O conteúdo do arquivo não corresponde à extensão informada.');
        }
        if ($detected === 'pdf') {
            self::checkPdf($path);
        }

        return ['extension' => $ext, 'mime' => self::TYPES[$ext]];
    }

    private static function textKind(string $path, string $head, string $ext): string
    {
        $content = (string) file_get_contents($path);
        if (str_contains($content, "\0")) {
            throw self::reject('file_type_not_allowed', 'Tipo de arquivo não aceito. Envie PDF, imagem (JPG, PNG, WebP), XML, OFX, CSV, TXT ou XLSX.');
        }
        $trimmed = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $head) ?? $head);
        if (stripos($content, '<!DOCTYPE') !== false || stripos($content, '<!ENTITY') !== false) {
            throw self::reject('file_unsafe', 'XML/OFX com DOCTYPE ou ENTITY não é aceito.');
        }
        if (str_starts_with($trimmed, 'OFXHEADER') || stripos($trimmed, '<OFX>') !== false) {
            return 'ofx';
        }
        if (str_starts_with($trimmed, '<')) {
            return 'xml';
        }

        return in_array($ext, ['csv', 'txt'], true) ? $ext : 'txt';
    }

    private static function checkPdf(string $path): void
    {
        $content = (string) file_get_contents($path);
        foreach (['/JavaScript', '/JS ', '/JS(', '/JS<', '/Launch', '/EmbeddedFile', '/RichMedia', '/OpenAction'] as $token) {
            if (stripos($content, $token) !== false) {
                throw self::reject('file_unsafe', 'PDF com conteúdo ativo (script, ação automática ou arquivo embutido) não é aceito.');
            }
        }
    }

    private static function checkXlsx(string $path): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw self::reject('file_type_not_allowed', 'Arquivo compactado não aceito.');
        }
        try {
            if ($zip->numFiles > 2000 || $zip->locateName('[Content_Types].xml') === false || $zip->locateName('xl/workbook.xml') === false) {
                throw self::reject('file_type_not_allowed', 'Só planilhas XLSX são aceitas entre arquivos compactados.');
            }
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = (string) ($stat['name'] ?? '');
                $total += (int) ($stat['size'] ?? 0);
                if (str_contains($name, 'vbaProject') || str_ends_with(strtolower($name), '.bin') && str_contains($name, 'activeX')) {
                    throw self::reject('file_unsafe', 'Planilha com macro não é aceita.');
                }
            }
            if ($total > 100 * 1024 * 1024) { // limite de descompressão (zip bomb)
                throw self::reject('file_unsafe', 'Planilha grande demais quando descompactada.');
            }
        } finally {
            $zip->close();
        }
    }

    private static function reject(string $code, string $message): BusinessRuleException
    {
        return new BusinessRuleException($code, $message, 422, ['file' => [$message]]);
    }
}
