<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

/**
 * Lists as files people open in Excel: an .xlsx (one sheet, a bold header row that stays in view, filters on) or a
 * UTF-8 CSV. Written here rather than with a library: a list is plain text and numbers, and the .xlsx format for that
 * is a handful of small XML files in a zip.
 */
final class Spreadsheet
{
    /** @param list<string> $headers @param iterable<list<string|int|float|null>> $rows */
    public static function csv(array $headers, iterable $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF"); // so Excel reads the accents and the cedi sign right
        fputcsv($out, $headers, escape: '');
        foreach ($rows as $row) {
            fputcsv($out, array_map(fn ($v) => self::safe($v), $row), escape: '');
        }
        rewind($out);

        return stream_get_contents($out);
    }

    /** @param list<string> $headers @param iterable<list<string|int|float|null>> $rows */
    public static function xlsx(string $sheet, array $headers, iterable $rows): string
    {
        $x = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $col = function (int $i): string {
            $s = '';
            for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
                $s = chr(65 + ($i - 1) % 26).$s;
            }

            return $s;
        };
        $cell = function ($v, string $ref, bool $head = false) use ($x) {
            if (is_int($v) || is_float($v)) {
                return "<c r=\"{$ref}\"><v>{$v}</v></c>";
            }
            $style = $head ? ' s="1"' : '';

            return $v === null || $v === '' ? '' : "<c r=\"{$ref}\" t=\"inlineStr\"{$style}><is><t xml:space=\"preserve\">{$x(self::safe($v))}</t></is></c>";
        };
        $data = '<row r="1">'.implode('', array_map(fn ($h, $i) => $cell($h, $col($i).'1', true), $headers, array_keys($headers))).'</row>';
        $n = 1;
        foreach ($rows as $row) {
            $n++;
            $data .= "<row r=\"{$n}\">".implode('', array_map(fn ($v, $i) => $cell($v, $col($i).$n), $row, array_keys($row))).'</row>';
        }
        $last = $col(max(0, count($headers) - 1)).$n;
        $widths = implode('', array_map(fn ($i) => '<col min="'.($i + 1).'" max="'.($i + 1).'" width="24" customWidth="1"/>', array_keys($headers)));

        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
                .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="'.$x(mb_substr($sheet, 0, 31)).'" sheetId="1" r:id="rId1"/></sheets>'
                .'<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">\''.$x(mb_substr($sheet, 0, 31)).'\'!$A$1:$'.preg_replace('/\d+$/', '', $last).'$'.$n.'</definedName></definedNames></workbook>',
            'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
                .'<borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs>'
                .'<cellXfs count="2"><xf/><xf fontId="1" applyFont="1"/></cellXfs></styleSheet>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
                ."<cols>{$widths}</cols><sheetData>{$data}</sheetData><autoFilter ref=\"A1:{$last}\"/></worksheet>",
        ];

        // Made in the app's own storage, not the system's temporary folder: that one differs between the web server,
        // "php artisan serve" and a Windows service, and may not be writable (tempnam() then warns, and fails here).
        $dir = storage_path('app/tmp');
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('The spreadsheet could not be made: the storage folder is not writable.');
        }
        $tmp = $dir.DIRECTORY_SEPARATOR.'xlsx-'.bin2hex(random_bytes(8)).'.zip';
        try {
            $zip = new ZipArchive;
            if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('The spreadsheet could not be made.');
            }
            foreach ($files as $name => $content) {
                $zip->addFromString($name, $content);
            }
            $zip->close();

            return (string) file_get_contents($tmp);
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    /** A cell starting = + - or @ would run as a formula in Excel: it is written as text with a leading apostrophe. */
    private static function safe(mixed $v): mixed
    {
        return is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$v : $v;
    }
}
