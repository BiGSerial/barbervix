<?php

namespace App\Domain\Reconciliation;

use App\Exceptions\BusinessRuleException;
use Carbon\CarbonImmutable;
use ZipArchive;

/**
 * Leitura de extratos (1.28). OFX 1.x (SGML) e 2.x (XML) por tags, sem carregar DTD nem entidades;
 * CSV e XLSX por mapeamento de colunas escolhido pela pessoa (com sugestão). Sem layouts
 * proprietários de adquirentes nesta entrega.
 */
final class StatementParser
{
    public const MAX_LINES = 5000;

    /**
     * @return array{account_ref: string|null, from: string|null, to: string|null, lines: list<array{date: string, amount_cents: int, description: string, reference: string|null}>}
     */
    public static function ofx(string $content): array
    {
        $content = self::utf8($content, (bool) preg_match('/CHARSET:\s*1252|encoding="(windows-1252|iso-8859-1)"/i', $content));
        if (stripos($content, '<OFX>') === false) {
            throw self::error('statement_invalid', 'Arquivo OFX sem o bloco <OFX>.');
        }
        $tag = fn (string $block, string $name): ?string => preg_match('/<'.$name.'>\s*([^<\r\n]*)/i', $block, $m) ? (trim($m[1]) !== '' ? trim(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8')) : null) : null;
        preg_match_all('/<STMTTRN>(.*?)(?=<\/STMTTRN>|<STMTTRN>|<\/BANKTRANLIST>)/is', $content, $blocks);
        $lines = [];
        foreach ($blocks[1] as $block) {
            $date = self::ofxDate((string) $tag($block, 'DTPOSTED'));
            $amount = self::cents((string) $tag($block, 'TRNAMT'));
            if ($date === null || $amount === null) {
                throw self::error('statement_invalid', 'Transação do OFX sem data ou valor válidos.');
            }
            if ($amount === 0) {
                continue;
            }
            $memo = trim(implode(' · ', array_filter([$tag($block, 'NAME'), $tag($block, 'MEMO')])));
            $lines[] = ['date' => $date, 'amount_cents' => $amount, 'description' => self::text($memo !== '' ? $memo : (string) $tag($block, 'TRNTYPE')),
                'reference' => self::ref($tag($block, 'FITID') ?? $tag($block, 'CHECKNUM'))];
        }
        $acct = preg_replace('/\D/', '', (string) $tag($content, 'ACCTID')) ?? '';

        return [
            'account_ref' => $acct !== '' ? substr($acct, -4) : null,
            'from' => self::ofxDate((string) $tag($content, 'DTSTART')), 'to' => self::ofxDate((string) $tag($content, 'DTEND')),
            'lines' => self::limit($lines),
        ];
    }

    /** @return list<list<string>> */
    public static function csvRows(string $content): array
    {
        $content = self::utf8(preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content, false);
        $lines = preg_split('/\r\n|\n|\r/', $content) ?: [];
        $first = (string) ($lines[0] ?? '');
        $delimiter = collect([';', ',', "\t"])->sortByDesc(fn ($d) => substr_count($first, $d))->first();
        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $rows[] = array_map(fn ($v) => trim((string) $v), str_getcsv($line, (string) $delimiter, '"', ''));
            if (count($rows) > self::MAX_LINES + 1) {
                break;
            }
        }

        return $rows;
    }

    /**
     * Primeira planilha do XLSX, sem fórmulas (só o valor gravado).
     *
     * @return list<list<string>>
     */
    public static function xlsxRows(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw self::error('statement_invalid', 'Planilha XLSX ilegível.');
        }
        try {
            $shared = [];
            $sst = $zip->getFromName('xl/sharedStrings.xml');
            if (is_string($sst)) {
                $xml = simplexml_load_string($sst, 'SimpleXMLElement', LIBXML_NONET);
                foreach ($xml !== false ? $xml->si : [] as $si) {
                    $shared[] = isset($si->t) ? (string) $si->t : implode('', array_map('strval', $si->xpath('.//*[local-name()="t"]') ?: []));
                }
            }
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            if (! is_string($sheet)) {
                throw self::error('statement_invalid', 'Planilha XLSX sem a primeira aba.');
            }
            $xml = simplexml_load_string($sheet, 'SimpleXMLElement', LIBXML_NONET);
            $rows = [];
            foreach ($xml !== false ? $xml->sheetData->row : [] as $row) {
                $cells = [];
                foreach ($row->c as $c) {
                    $col = self::column((string) $c['r']);
                    $type = (string) $c['t'];
                    $value = match ($type) {
                        's' => $shared[(int) $c->v] ?? '',
                        'inlineStr' => (string) ($c->is->t ?? ''),
                        default => (string) $c->v,
                    };
                    $cells[$col] = trim($value);
                }
                if ($cells === []) {
                    continue;
                }
                $max = max(array_keys($cells));
                $rows[] = array_map(fn ($i) => $cells[$i] ?? '', range(0, $max));
                if (count($rows) > self::MAX_LINES + 1) {
                    break;
                }
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    /**
     * Sugere o mapeamento pelo cabeçalho (data, valor ou débito/crédito, descrição, documento).
     *
     * @param  list<string>  $headers
     * @return array<string, int|string|bool|null>
     */
    public static function guess(array $headers): array
    {
        $find = function (array $words) use ($headers): ?int {
            foreach ($headers as $i => $h) {
                $n = strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $h) ?: $h);
                foreach ($words as $w) {
                    if (str_contains($n, $w)) {
                        return $i;
                    }
                }
            }

            return null;
        };

        return [
            'has_header' => true, 'date_format' => 'd/m/Y',
            'date' => $find(['data', 'date', 'dt ']), 'amount' => $find(['valor', 'amount', 'montante', 'quantia']),
            'debit' => $find(['debito', 'saida', 'debit']), 'credit' => $find(['credito', 'entrada', 'credit']),
            'description' => $find(['descri', 'historico', 'lancamento', 'memo', 'detalhe']), 'reference' => $find(['documento', 'referencia', 'doc', 'id']),
        ];
    }

    /**
     * Linhas de tabela → transações, pelo mapeamento informado.
     *
     * @param  list<list<string>>  $rows
     * @param  array{has_header?: bool, date_format?: string, date: int, amount?: int|null, debit?: int|null, credit?: int|null, description: int, reference?: int|null}  $map
     * @return array{account_ref: null, from: string|null, to: string|null, lines: list<array{date: string, amount_cents: int, description: string, reference: string|null}>}
     */
    public static function table(array $rows, array $map): array
    {
        if (($map['has_header'] ?? true) === true) {
            array_shift($rows);
        }
        $format = in_array($map['date_format'] ?? 'd/m/Y', ['d/m/Y', 'Y-m-d', 'm/d/Y', 'd/m/y'], true) ? ($map['date_format'] ?? 'd/m/Y') : 'd/m/Y';
        $lines = [];
        foreach ($rows as $n => $row) {
            $date = self::tableDate((string) ($row[$map['date']] ?? ''), $format);
            if (isset($map['amount'])) {
                $amount = self::cents((string) ($row[$map['amount']] ?? ''));
            } else {
                $debit = self::cents((string) ($row[(int) ($map['debit'] ?? -1)] ?? '')) ?? 0;
                $credit = self::cents((string) ($row[(int) ($map['credit'] ?? -1)] ?? '')) ?? 0;
                $amount = $credit !== 0 || $debit !== 0 ? abs($credit) - abs($debit) : null;
            }
            if ($date === null || $amount === null) {
                // linhas de saldo/totais sem data ou sem valor ficam de fora; data presente e valor inválido é erro
                if ($date !== null && trim(implode('', $row)) !== '' && ! preg_match('/saldo/i', implode(' ', $row))) {
                    throw self::error('statement_invalid', 'Linha '.($n + 2).': valor inválido. Confira a coluna de valor.');
                }

                continue;
            }
            if ($amount === 0) {
                continue;
            }
            $lines[] = ['date' => $date, 'amount_cents' => $amount, 'description' => self::text((string) ($row[$map['description']] ?? '')),
                'reference' => isset($map['reference']) ? self::ref($row[$map['reference']] ?? null) : null];
        }

        return ['account_ref' => null, 'from' => null, 'to' => null, 'lines' => self::limit($lines)];
    }

    public static function cents(string $v): ?int
    {
        $v = trim(str_replace(['R$', ' ', "\u{00A0}"], '', $v));
        $negative = str_starts_with($v, '-') || str_ends_with($v, '-') || (str_starts_with($v, '(') && str_ends_with($v, ')')) || str_ends_with(strtoupper($v), 'D');
        $v = trim($v, '-()+DdCc');
        if ($v === '') {
            return null;
        }
        if (str_contains($v, ',') && str_contains($v, '.')) {
            $v = strrpos($v, ',') > strrpos($v, '.') ? str_replace(['.', ','], ['', '.'], $v) : str_replace(',', '', $v);
        } elseif (str_contains($v, ',')) {
            $v = str_replace(',', '.', $v);
        }
        if (! preg_match('/^\d+(\.\d{1,2})?$/', $v)) {
            return null;
        }
        [$int, $dec] = array_pad(explode('.', $v), 2, '0');
        $cents = (int) $int * 100 + (int) str_pad($dec, 2, '0');

        return $negative ? -$cents : $cents;
    }

    private static function ofxDate(string $v): ?string
    {
        if (! preg_match('/^(\d{4})(\d{2})(\d{2})/', $v, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return "{$m[1]}-{$m[2]}-{$m[3]}";
    }

    private static function tableDate(string $v, string $format): ?string
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        if (preg_match('/^\d{5}(\.\d+)?$/', $v)) { // data serial do Excel
            return CarbonImmutable::create(1899, 12, 30)?->addDays((int) $v)->toDateString();
        }
        $v = preg_replace('/\s.*$/', '', $v) ?? $v; // ignora hora
        $date = CarbonImmutable::createFromFormat('!'.$format, $v);

        return $date !== null && $date->format($format) === $v ? $date->toDateString() : null;
    }

    private static function column(string $ref): int
    {
        $letters = preg_replace('/\d/', '', strtoupper($ref)) ?? 'A';
        $n = 0;
        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return max(0, $n - 1);
    }

    private static function utf8(string $content, bool $latin): string
    {
        return $latin || ! mb_check_encoding($content, 'UTF-8') ? (mb_convert_encoding($content, 'UTF-8', 'Windows-1252') ?: '') : $content;
    }

    private static function text(string $v): string
    {
        $v = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]/u', ' ', $v) ?? '') ?? '');

        return mb_substr($v !== '' ? $v : 'Sem descrição', 0, 200);
    }

    private static function ref(?string $v): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : mb_substr($v, 0, 80);
    }

    /**
     * @param  list<array{date: string, amount_cents: int, description: string, reference: string|null}>  $lines
     * @return list<array{date: string, amount_cents: int, description: string, reference: string|null}>
     */
    private static function limit(array $lines): array
    {
        if (count($lines) > self::MAX_LINES) {
            throw self::error('statement_too_large', 'Extrato com mais de '.self::MAX_LINES.' lançamentos. Divida o período.');
        }

        return $lines;
    }

    private static function error(string $code, string $message): BusinessRuleException
    {
        return new BusinessRuleException($code, $message, 422, ['file' => [$message]]);
    }
}
