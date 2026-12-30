<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use RuntimeException;
use SimpleXMLElement;
use UnexpectedValueException;
use ZipArchive;

/**
 * A single-sheet .xlsx written by hand, for listings where a CSV would hurt: Excel reads
 * a CSV IC like 000819010793 as a number, drops the leading zeros and shows 12-digit ICs
 * as 9.7E+11. Here strings are inline strings (kept as typed, never run as formulas) and
 * floats are numeric cells shown as #,##0.00, ints plain. Header row and any row flagged bold are bold.
 *
 * writeReport() is the printed-sheet variant: title lines, a merged group row, frozen panes,
 * a ruled totals row and landscape print setup. Still one sheet and a fixed set of styles;
 * reach for a spreadsheet package if a second sheet or free styling is ever needed.
 *
 * read() is the matching reader for uploads: first sheet only, values only (a formula cell
 * gives its stored result), text and date cells. It reads the few parts it needs into
 * memory with a byte cap each, never extracts to disk, and refuses any part with a DOCTYPE,
 * so no entity is ever expanded or fetched.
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
     * @param  list<int>  $textColumns  Column indexes formatted as Text (@), so a date typed there stays
     *                                  as typed whatever the computer's region; also $blankRows rows below.
     */
    public static function write(string $sheetName, array $header, array $rows, array $boldRows = [], array $textColumns = [], int $blankRows = 0): string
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
        $cols = implode('', array_map(fn (int $w, int $i) => '<col min="'.($i + 1).'" max="'.($i + 1).'" width="'.min($w + 3, 60).'"'
            .(in_array($i, $textColumns, true) ? ' style="4"' : '').' customWidth="1"/>', $widths, array_keys($widths)));

        $xmlRows = [self::row(1, $header, true)];
        foreach ($rows as $i => $row) {
            $xmlRows[] = self::row($i + 2, $row + array_fill_keys($textColumns, null), in_array($i, $boldRows, true), $textColumns);
        }
        // Text-formatted empty cells below the data too, for apps that ignore the column style.
        for ($i = 0; $i < $blankRows; $i++) {
            $xmlRows[] = self::row(count($rows) + $i + 2, array_fill_keys($textColumns, null), false, $textColumns);
        }

        // Styles: 0 default, 1 bold text, 2 #,##0.00, 3 bold #,##0.00, 4 Text (@).
        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="5"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="4" fontId="1" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'
            .'<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';

        return self::package($sheetName, $styles, '<cols>'.$cols.'</cols><sheetData>'.implode('', $xmlRows).'</sheetData>');
    }

    /**
     * A titled listing laid out like a printed sheet, written to a temp file whose path is returned:
     * title lines, a blank row, a group row whose labels are merged over their columns, the column
     * row, the data, then a bold totals row ruled single above and double below. The two header
     * rows and $frozenColumns columns stay in view and repeat on each printed page; the page is
     * landscape and fits one page wide. Text is always an inline string, never a formula;
     * floats are #,##0.00 with a minus when negative; null leaves the cell blank.
     *
     * @param  list<string>  $title  Lines above the table; the first is the heading.
     * @param  list<array{0: string, 1: int, 2: int}>  $groups  [label, first column, last column]
     * @param  list<string>  $header
     * @param  list<list<string|int|float|null>>  $rows
     * @param  list<string|int|float|null>  $totals
     * @param  list<int>  $boldColumns  Column indexes set in bold in every data row.
     */
    public static function writeReport(string $sheetName, array $title, array $groups, array $header, array $rows, array $totals, array $boldColumns = [], int $frozenColumns = 0): string
    {
        $last = count($header) - 1;
        $groupRow = count($title) + 2;
        $headerRow = $groupRow + 1;

        // Same sizing as write(): each column to its longest shown value, capped for long text.
        $widths = [];
        foreach ([$header, ...$rows, $totals] as $row) {
            foreach ($row as $i => $value) {
                $shown = is_float($value) ? number_format($value, 2) : (string) $value;
                $widths[$i] = max($widths[$i] ?? 0, mb_strlen($shown));
            }
        }
        // A column's label sits right over figures; a text column (any string in the data) keeps it left.
        $text = [];
        foreach ($rows as $row) {
            foreach ($row as $i => $value) {
                $text[$i] = ($text[$i] ?? false) || is_string($value);
            }
        }
        $cols = implode('', array_map(fn (int $w, int $i) => '<col min="'.($i + 1).'" max="'.($i + 1).'" width="'.max(6, min($w + 3, 45)).'" customWidth="1"/>', $widths, array_keys($widths)));

        $xmlRows = [];
        foreach ($title as $i => $line) {
            $xmlRows[] = '<row r="'.($i + 1).'"><c r="A'.($i + 1).'" t="inlineStr"'.($i === 0 ? ' s="4"' : '').'><is><t xml:space="preserve">'.self::escape($line).'</t></is></c></row>';
        }

        // Every cell of both header rows carries the shaded style, so the band runs unbroken.
        $labels = array_fill(0, $last + 1, null);
        $merges = [];
        foreach ($groups as [$label, $from, $to]) {
            $labels[$from] = $label;
            if ($to > $from) {
                $merges[] = '<mergeCell ref="'.self::column($from).$groupRow.':'.self::column($to).$groupRow.'"/>';
            }
        }
        $xmlRows[] = self::styledRow($groupRow, $labels, fn () => 5);
        $xmlRows[] = self::styledRow($headerRow, $header, fn (int $i) => ($text[$i] ?? false) ? 6 : 7);

        foreach ($rows as $i => $row) {
            $xmlRows[] = self::styledRow($headerRow + 1 + $i, $row, fn (int $c, $v) => match (true) {
                is_float($v) => in_array($c, $boldColumns, true) ? 3 : 2,
                in_array($c, $boldColumns, true) => 1,
                default => 0,
            }, false);
        }
        $xmlRows[] = self::styledRow($headerRow + 1 + count($rows), $totals + array_fill(0, $last + 1, null), fn (int $c, $v) => is_float($v) ? 9 : 8);

        $topLeft = self::column($frozenColumns).($headerRow + 1);
        $pane = $frozenColumns > 0
            ? '<pane xSplit="'.$frozenColumns.'" ySplit="'.$headerRow.'" topLeftCell="'.$topLeft.'" activePane="bottomRight" state="frozen"/><selection pane="bottomRight" activeCell="'.$topLeft.'" sqref="'.$topLeft.'"/>'
            : '<pane ySplit="'.$headerRow.'" topLeftCell="'.$topLeft.'" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft" activeCell="'.$topLeft.'" sqref="'.$topLeft.'"/>';

        // Styles: 0 default, 1 bold, 2 #,##0.00, 3 bold #,##0.00, 4 heading, 5 group (shaded, centred),
        // 6 column label (shaded, rule below), 7 the same right-aligned, 8 total, 9 total #,##0.00.
        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="3"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font></fonts>'
            .'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFEDEDED"/><bgColor indexed="64"/></patternFill></fill></fills>'
            .'<borders count="3"><border><left/><right/><top/><bottom/><diagonal/></border>'
            .'<border><left/><right/><top/><bottom style="thin"><color auto="1"/></bottom><diagonal/></border>'
            .'<border><left/><right/><top style="thin"><color auto="1"/></top><bottom style="double"><color auto="1"/></bottom><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="10"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="4" fontId="1" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'
            .'<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="center"/></xf>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right"/></xf>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="2" xfId="0" applyFont="1" applyBorder="1"/>'
            .'<xf numFmtId="4" fontId="1" fillId="0" borderId="2" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1"/></cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';

        $sheet = '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            .'<sheetViews><sheetView workbookViewId="0">'.$pane.'</sheetView></sheetViews>'
            .'<cols>'.$cols.'</cols><sheetData>'.implode('', $xmlRows).'</sheetData>'
            .($merges === [] ? '' : '<mergeCells count="'.count($merges).'">'.implode('', $merges).'</mergeCells>')
            .'<printOptions horizontalCentered="1"/>'
            .'<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/>'
            .'<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>';

        return self::package($sheetName, $styles, $sheet, '$'.$groupRow.':$'.$headerRow);
    }

    /**
     * One row where $style(column, value) picks each cell's style index. Numbers are numeric
     * cells, text inline strings. A null cell is written empty with its style when $keepEmpty,
     * so shading and rules stay continuous, and left out otherwise.
     *
     * @param  array<int, string|int|float|null>  $cells
     * @param  callable(int, string|int|float|null): int  $style
     */
    private static function styledRow(int $number, array $cells, callable $style, bool $keepEmpty = true): string
    {
        ksort($cells);
        $xml = '';
        foreach ($cells as $i => $value) {
            $ref = self::column($i).$number;
            $s = $style($i, $value);
            $attr = $s === 0 ? '' : ' s="'.$s.'"';
            $xml .= match (true) {
                $value === null || $value === '' => $keepEmpty ? '<c r="'.$ref.'"'.$attr.'/>' : '',
                is_int($value) || is_float($value) => '<c r="'.$ref.'"'.$attr.'><v>'.$value.'</v></c>',
                default => '<c r="'.$ref.'" t="inlineStr"'.$attr.'><is><t xml:space="preserve">'.self::escape($value).'</t></is></c>',
            };
        }

        return '<row r="'.$number.'">'.$xml.'</row>';
    }

    /**
     * Zip one sheet into a workbook in a temp file and return its path. $sheet is the worksheet's
     * inner XML; $printRows (e.g. "$4:$5") repeats those rows at the top of each printed page.
     */
    private static function package(string $sheetName, string $styles, string $sheet, ?string $printRows = null): string
    {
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
            .'<sheets><sheet name="'.$name.'" sheetId="1" r:id="rId1"/></sheets>'
            .($printRows === null ? '' : '<definedNames><definedName name="_xlnm.Print_Titles" localSheetId="0">\''.str_replace('&apos;', '&apos;&apos;', $name).'\'!'.$printRows.'</definedName></definedNames>')
            .'</workbook>');
        $zip->addFromString('xl/styles.xml', $styles);
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .$sheet.'</worksheet>');
        $zip->close();

        return $path;
    }

    /** Cap on each XML part read from an upload, uncompressed. */
    public const MAX_PART_BYTES = 10 * 1024 * 1024;

    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** Built-in number formats that are dates (ECMA-376 18.8.30). */
    private const DATE_FORMAT_IDS = [14, 15, 16, 17, 18, 19, 20, 21, 22, 45, 46, 47];

    /**
     * The first sheet's rows, keyed by sheet row number, each a list of cells keyed by column
     * index (0 = A). A cell is a string (text), a float (a plain number), a DateTimeImmutable
     * (a number formatted as a date, 1900 or 1904 date system) or absent when empty.
     *
     * @return array<int, array<int, string|float|DateTimeImmutable>>
     *
     * @throws UnexpectedValueException with a message fit to show the user
     */
    public static function read(string $path, int $maxRows): array
    {
        $invalid = 'This file is not a valid Excel workbook (.xlsx). Save it from Excel as "Excel Workbook" and upload it again.';
        if (! self::available()) {
            throw new UnexpectedValueException('The PHP zip extension is needed to read Excel files.');
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new UnexpectedValueException($invalid);
        }

        try {
            $workbook = self::part($zip, 'xl/workbook.xml', $invalid);
            $date1904 = in_array(strtolower(self::attr($workbook->workbookPr, 'date1904')), ['1', 'true'], true);

            // The first <sheet> in the workbook, found through its relationship id.
            $sheetPath = 'xl/worksheets/sheet1.xml';
            $relId = isset($workbook->sheets->sheet[0]) ? (string) ($workbook->sheets->sheet[0]->attributes(self::NS_REL)['id'] ?? '') : '';
            $rels = $zip->locateName('xl/_rels/workbook.xml.rels') !== false ? self::part($zip, 'xl/_rels/workbook.xml.rels', $invalid) : null;
            foreach ($rels->Relationship ?? [] as $rel) {
                if (self::attr($rel, 'Id') === $relId) {
                    $target = ltrim(self::attr($rel, 'Target'), '/');
                    $sheetPath = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
                }
            }

            $strings = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                foreach (self::part($zip, 'xl/sharedStrings.xml', $invalid)->si as $si) {
                    $strings[] = self::text($si);
                }
            }

            // Style index => is it a date format.
            $dateStyles = [];
            if ($zip->locateName('xl/styles.xml') !== false) {
                $styles = self::part($zip, 'xl/styles.xml', $invalid);
                $custom = [];
                foreach ($styles->numFmts->numFmt ?? [] as $fmt) {
                    $custom[(int) self::attr($fmt, 'numFmtId')] = self::isDateFormatCode(self::attr($fmt, 'formatCode'));
                }
                foreach ($styles->cellXfs->xf ?? [] as $xf) {
                    $id = (int) self::attr($xf, 'numFmtId');
                    $dateStyles[] = $custom[$id] ?? in_array($id, self::DATE_FORMAT_IDS, true);
                }
            }

            $sheet = self::part($zip, $sheetPath, $invalid);
        } finally {
            $zip->close();
        }

        $rows = [];
        $filled = 0;
        foreach ($sheet->sheetData->row ?? [] as $row) {
            $number = (int) self::attr($row, 'r') ?: (int) (array_key_last($rows) ?? 0) + 1;
            $cells = [];
            $next = 0;
            foreach ($row->c as $c) {
                $col = preg_match('/^([A-Z]+)/', self::attr($c, 'r'), $m) ? self::columnIndex($m[1]) : $next;
                $next = $col + 1;
                $value = self::cellValue($c, $strings, $dateStyles, $date1904);
                if ($value !== null && $value !== '') {
                    $cells[$col] = $value;
                }
            }
            // Rows holding a value count against the cap; formatted empty rows (the template's) do not.
            if ($cells !== [] && ++$filled > $maxRows) {
                throw new UnexpectedValueException('The sheet has more than '.number_format($maxRows).' rows. Split it into smaller files.');
            }
            $rows[$number] = $cells;
        }

        return $rows;
    }

    /** The children of one XML part's root, size-capped and refused if the part carries a DOCTYPE. */
    private static function part(ZipArchive $zip, string $name, string $invalid): SimpleXMLElement
    {
        $xml = $zip->getFromName($name, self::MAX_PART_BYTES + 1);
        if (! is_string($xml) || $xml === '') {
            throw new UnexpectedValueException($invalid);
        }
        if (strlen($xml) > self::MAX_PART_BYTES) {
            throw new UnexpectedValueException('The workbook is too large to read. Keep only the sheet you need and upload it again.');
        }
        // UTF-8 only: a UTF-16 part could hide "<!DOCTYPE" from the byte search below.
        if (str_contains($xml, "\0") || ! mb_check_encoding($xml, 'UTF-8') || preg_match('/^\s*<\?xml[^>]*encoding=["\'](?!utf-8["\'])/i', $xml) === 1
            || stripos($xml, '<!DOCTYPE') !== false) {
            throw new UnexpectedValueException($invalid);
        }
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        // And checked again on the parsed tree, before any node is read.
        if ($doc === false || dom_import_simplexml($doc)->ownerDocument?->doctype !== null) {
            throw new UnexpectedValueException($invalid);
        }
        // Children in the root's own namespace, so a prefixed file (<x:worksheet>) reads the same.
        $ns = array_values($doc->getNamespaces())[0] ?? null;

        return $ns === null ? $doc : $doc->children($ns);
    }

    /**
     * @param  list<string>  $strings
     * @param  list<bool>  $dateStyles
     */
    private static function cellValue(SimpleXMLElement $c, array $strings, array $dateStyles, bool $date1904): string|float|DateTimeImmutable|null
    {
        $type = self::attr($c, 't') ?: 'n';
        $raw = isset($c->v) ? (string) $c->v : null;

        return match ($type) {
            's' => $raw === null ? null : ($strings[(int) $raw] ?? null),
            'inlineStr' => isset($c->is) ? self::text($c->is) : null,
            'str', 'e' => $raw,
            'b' => $raw === null ? null : ($raw === '1' ? 'TRUE' : 'FALSE'),
            'd' => $raw === null ? null : (DateTimeImmutable::createFromFormat('!Y-m-d', substr($raw, 0, 10)) ?: $raw),
            default => match (true) {
                $raw === null || ! is_numeric($raw) => $raw,
                ($dateStyles[(int) self::attr($c, 's')] ?? false) && (float) $raw >= 1 => self::serialToDate((float) $raw, $date1904),
                default => (float) $raw,
            },
        };
    }

    /** An unprefixed attribute (no namespace), read the same whatever namespace context the element is in. */
    private static function attr(?SimpleXMLElement $el, string $name): string
    {
        return $el === null ? '' : (string) ($el->attributes()[$name] ?? '');
    }

    /** Text of a shared string or inline string: plain <t>, or rich-text runs, never phonetic hints. */
    private static function text(SimpleXMLElement $node): string
    {
        if (isset($node->t)) {
            return (string) $node->t;
        }
        $text = '';
        foreach ($node->r as $run) {
            $text .= (string) $run->t;
        }

        return $text;
    }

    /** Whole days only; a time part is dropped. 1900 system counts from 30 Dec 1899 (Excel's leap-year quirk included). */
    private static function serialToDate(float $serial, bool $date1904): DateTimeImmutable
    {
        $base = new DateTimeImmutable($date1904 ? '1904-01-01' : '1899-12-30');

        return $base->modify('+'.(int) floor($serial).' days');
    }

    /** A custom format is a date when, outside quoted text, escapes and [..] blocks, it has a day or year, or a month without hours. */
    private static function isDateFormatCode(string $code): bool
    {
        $bare = (string) preg_replace(['/"[^"]*"/', '/\\\\./', '/\[[^\]]*\]/'], '', $code);

        return preg_match('/[dy]/i', $bare) === 1 || (preg_match('/m/i', $bare) === 1 && preg_match('/[hs]/i', $bare) !== 1);
    }

    /** A → 0, Z → 25, AA → 26. */
    private static function columnIndex(string $letters): int
    {
        $n = 0;
        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }

    /**
     * @param  array<int, string|int|float|null>  $cells
     * @param  list<int>  $textColumns
     */
    private static function row(int $number, array $cells, bool $bold, array $textColumns = []): string
    {
        ksort($cells);
        $xml = '';
        foreach ($cells as $i => $value) {
            $ref = self::column($i).$number;
            $text = ! $bold && in_array($i, $textColumns, true);
            if ($value === null || $value === '') {
                $xml .= $text ? '<c r="'.$ref.'" s="4"/>' : '';

                continue;
            }
            if ($text) {
                $xml .= '<c r="'.$ref.'" t="inlineStr" s="4"><is><t xml:space="preserve">'.self::escape((string) $value).'</t></is></c>';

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
