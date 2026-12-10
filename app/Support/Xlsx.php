<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;
use ZipArchive;

/**
 * A single-sheet .xlsx written by hand, for listings where a CSV would hurt: Excel reads
 * a CSV IC like 000819010793 as a number, drops the leading zeros and shows 12-digit ICs
 * as 9.7E+11. Here strings are inline strings (kept as typed, never run as formulas) and
 * floats are numeric cells shown as #,##0.00, ints plain. Header row and any row flagged bold are bold.
 *
 * ponytail: one sheet, two styles. Reach for a spreadsheet package if merged cells,
 * widths per column or a second sheet are ever needed.
 */
final class Xlsx
{
    public static function available(): bool
    {
        return class_exists(ZipArchive::class);
    }

    /**
     * Write the workbook to a temp file and return its path. The caller sends and deletes it.
     *
     * @param  list<string>  $header
     * @param  list<list<string|int|float|null>>  $rows
     * @param  list<int>  $boldRows  Indexes into $rows (e.g. a totals row) to set in bold.
     */
    public static function write(string $sheetName, array $header, array $rows, array $boldRows = []): string
    {
        if (! self::available()) {
            throw new RuntimeException('The PHP zip extension is needed for Excel downloads.');
        }

        // Excel gives every column ~8 characters and shows a money cell that doesn't fit as
        // ########, so size each column to its longest value, money as it will be displayed.
        $widths = [];
        foreach ([$header, ...$rows] as $row) {
            foreach ($row as $i => $value) {
                $shown = is_float($value) ? number_format($value, 2) : (string) $value;
                $widths[$i] = max($widths[$i] ?? 0, mb_strlen($shown));
            }
        }
        $cols = implode('', array_map(fn (int $w, int $i) => '<col min="'.($i + 1).'" max="'.($i + 1).'" width="'.min($w + 3, 60).'" customWidth="1"/>', $widths, array_keys($widths)));

        $xmlRows = [self::row(1, $header, true)];
        foreach ($rows as $i => $row) {
            $xmlRows[] = self::row($i + 2, $row, in_array($i, $boldRows, true));
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>');
        // Excel caps sheet names at 31 characters and refuses []:*?/\ in them.
        $name = self::escape(mb_substr((string) preg_replace('/[\[\]:*?\/\\\\]/', ' ', $sheetName), 0, 31));
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="'.$name.'" sheetId="1" r:id="rId1"/></sheets></workbook>');
        // Styles: 0 default, 1 bold text, 2 #,##0.00, 3 bold #,##0.00.
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="4" fontId="1" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/></cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<cols>'.$cols.'</cols><sheetData>'.implode('', $xmlRows).'</sheetData></worksheet>');
        $zip->close();

        return $path;
    }

    /** @param  list<string|int|float|null>  $cells */
    private static function row(int $number, array $cells, bool $bold): string
    {
        $xml = '';
        foreach ($cells as $i => $value) {
            $ref = self::column($i).$number;
            if ($value === null || $value === '') {
                continue;
            }
            // Floats are money (#,##0.00); ints stay plain, like a row number.
            $xml .= is_int($value) || is_float($value)
                ? '<c r="'.$ref.'" s="'.(is_float($value) ? ($bold ? 3 : 2) : ($bold ? 1 : 0)).'"><v>'.$value.'</v></c>'
                : '<c r="'.$ref.'" t="inlineStr"'.($bold ? ' s="1"' : '').'><is><t xml:space="preserve">'.self::escape($value).'</t></is></c>';
        }

        return '<row r="'.$number.'">'.$xml.'</row>';
    }

    /** 0 → A, 25 → Z, 26 → AA. */
    private static function column(int $index): string
    {
        $letters = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letters = chr(65 + ($n - 1) % 26).$letters;
        }

        return $letters;
    }

    /** XML-escape and drop the control characters XML 1.0 can't carry. */
    private static function escape(string $value): string
    {
        return htmlspecialchars((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
