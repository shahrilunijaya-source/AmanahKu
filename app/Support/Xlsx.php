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
     * a title band (heading, sub-heading, one grey line of details), a blank row, a group row whose
     * labels are merged over their columns and shaded in each group's colour, the column row with a
     * filter, the data with light row lines, then a strong totals row ruled single above and double
     * below. Key columns are bold on a soft tint of their group's colour. The two header rows and
     * $frozenColumns columns stay in view and repeat on each printed page; the page is A4 landscape,
     * one page wide, numbered in the footer. Text is always an inline string, never a formula;
     * floats are #,##0.00, a zero shows as "–" (the value stays 0); null leaves the cell blank.
     * A "\n" in a column label breaks it over two lines.
     *
     * @param  list<string>  $title  Lines above the table: heading, sub-heading, details.
     * @param  list<array{0: string, 1: int, 2: int, 3: string}>  $groups  [label, first column, last column, RRGGBB]
     * @param  list<string>  $header
     * @param  list<list<string|int|float|null>>  $rows
     * @param  list<string|int|float|null>  $totals
     * @param  list<int>  $keyColumns  Column indexes set in bold on a tint in every row.
     * @param  string  $footer  Page footer, with Excel's &P (page) and &N (pages) codes.
     */
    public static function writeReport(string $sheetName, array $title, array $groups, array $header, array $rows, array $totals, array $keyColumns = [], int $frozenColumns = 0, string $footer = 'Page &P of &N'): string
    {
        $last = count($header) - 1;
        $groupRow = count($title) + 2;
        $headerRow = $groupRow + 1;
        $lastRow = $headerRow + count($rows);

        // Each column to its longest shown value (a label by its longest line), capped for long text.
        $widths = [];
        foreach ([$header, ...$rows, $totals] as $row) {
            foreach ($row as $i => $value) {
                $shown = is_float($value) ? number_format($value, 2) : (string) $value;
                $longest = max(array_map('mb_strlen', explode("\n", $shown)));
                $widths[$i] = max($widths[$i] ?? 0, $longest);
            }
        }
        // A column's label sits right over figures; a column without a single number (text, or
        // empty all the way down like unused remarks) keeps it left.
        $figures = [];
        $counter = [];
        foreach ($rows as $row) {
            foreach ($row as $i => $value) {
                $figures[$i] = ($figures[$i] ?? false) || is_int($value) || is_float($value);
                $counter[$i] = ($counter[$i] ?? true) && ($value === null || is_int($value));
            }
        }
        // A column of whole numbers only (the row number) is centred, clear of the name beside it.
        $align = fn (int $i) => match (true) {
            ! ($figures[$i] ?? false) => 'left',
            $counter[$i] ?? false => 'center',
            default => '',
        };
        $text = array_map(fn (int $i) => ! ($figures[$i] ?? false), array_combine(array_keys($header), array_keys($header)));
        // A text column gets room to breathe even when it is empty all the way down.
        $cols = implode('', array_map(fn (int $w, int $i) => '<col min="'.($i + 1).'" max="'.($i + 1).'" width="'.max($text[$i] ?? false ? 14 : 6, min($w + 3, 45)).'" customWidth="1"/>', $widths, array_keys($widths)));

        // Style table built as cells ask for it: [font, fill, border, numFmt, align] => cellXfs index.
        $fills = ['<fill><patternFill patternType="none"/></fill>', '<fill><patternFill patternType="gray125"/></fill>'];
        $fillOf = [];
        $fill = function (?string $rgb) use (&$fills, &$fillOf): int {
            if ($rgb === null) {
                return 0;
            }
            if (! isset($fillOf[$rgb])) {
                $fillOf[$rgb] = count($fills);
                $fills[] = '<fill><patternFill patternType="solid"><fgColor rgb="FF'.$rgb.'"/><bgColor indexed="64"/></patternFill></fill>';
            }

            return $fillOf[$rgb];
        };
        $xfs = ['<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'];
        $xfOf = [];
        $style = function (int $font, int $fillId, int $border, int $format, string $align = '', bool $wrap = false) use (&$xfs, &$xfOf): int {
            $key = "$font|$fillId|$border|$format|$align|".(int) $wrap;
            if (! isset($xfOf[$key])) {
                // Every cell centred vertically so text and figures share a line; left-aligned text gets a
                // one-character indent, so it never touches the figure to its left.
                $alignment = '<alignment'.($align === '' ? '' : ' horizontal="'.$align.'"'.($align === 'left' ? ' indent="1"' : '')).' vertical="center"'.($wrap ? ' wrapText="1"' : '').'/>';
                $xfOf[$key] = count($xfs);
                $xfs[] = '<xf numFmtId="'.$format.'" fontId="'.$font.'" fillId="'.$fillId.'" borderId="'.$border.'" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"'
                    .' applyAlignment="1">'.$alignment.'</xf>';
            }

            return $xfOf[$key];
        };
        // Fonts: 0 normal, 1 bold, 2 heading, 3 sub-heading, 4 grey details. Borders: 0 none,
        // 1 rule below the column row, 2 light row line, 3 totals (thin above, double below).
        // Number format 164: thousands and two decimals, a minus when negative, "–" for zero.
        $money = 164;

        // Each column's group colour; the tint for key columns is the same hue, lighter.
        $groupOf = array_fill(0, $last + 1, null);
        foreach ($groups as [, $from, $to, $rgb]) {
            for ($c = $from; $c <= $to; $c++) {
                $groupOf[$c] = $rgb;
            }
        }
        $tint = fn (?string $rgb) => $rgb === null ? null : implode('', array_map(fn (string $h) => sprintf('%02X', (int) round(255 - (255 - hexdec($h)) * 0.45)), str_split($rgb, 2)));

        $xmlRows = [];
        $titleStyles = [$style(2, 0, 0, 0), $style(3, 0, 0, 0), $style(4, 0, 0, 0)];
        foreach ($title as $i => $line) {
            $height = [0 => ' ht="24" customHeight="1"', 1 => ' ht="18" customHeight="1"'][$i] ?? '';
            $xmlRows[] = '<row r="'.($i + 1).'"'.$height.'><c r="A'.($i + 1).'" t="inlineStr" s="'.$titleStyles[min($i, 2)].'"><is><t xml:space="preserve">'.self::escape($line).'</t></is></c></row>';
        }

        $neutral = 'ECE9E1';
        $labels = array_fill(0, $last + 1, null);
        $merges = [];
        foreach ($groups as [$label, $from, $to]) {
            $labels[$from] = $label;
            if ($to > $from) {
                $merges[] = '<mergeCell ref="'.self::column($from).$groupRow.':'.self::column($to).$groupRow.'"/>';
            }
        }
        $xmlRows[] = self::styledRow($groupRow, $labels, fn (int $c) => $style(1, $fill($groupOf[$c] ?? $neutral), 0, 0, 'center'), true, ' ht="20" customHeight="1"');
        $xmlRows[] = self::styledRow($headerRow, $header, fn (int $c) => $style(1, $fill('F7F6F2'), 1, 0, $align($c) === '' ? 'right' : $align($c), true), true, ' ht="32" customHeight="1"');

        foreach ($rows as $i => $row) {
            $xmlRows[] = self::styledRow($headerRow + 1 + $i, $row + array_fill(0, $last + 1, null), function (int $c, $v) use ($style, $fill, $keyColumns, $groupOf, $tint, $money, $align): int {
                $key = in_array($c, $keyColumns, true);

                return $style($key ? 1 : 0, $key ? $fill($tint($groupOf[$c])) : 0, 2, is_float($v) || $key ? $money : 0, $align($c));
            });
        }
        $xmlRows[] = self::styledRow($lastRow + 1, $totals + array_fill(0, $last + 1, null), fn (int $c, $v) => $style(1, $fill(in_array($c, $keyColumns, true) ? $groupOf[$c] : $neutral), 3, is_float($v) ? $money : 0, $align($c)), true, ' ht="20" customHeight="1"');

        $topLeft = self::column($frozenColumns).($headerRow + 1);
        $pane = $frozenColumns > 0
            ? '<pane xSplit="'.$frozenColumns.'" ySplit="'.$headerRow.'" topLeftCell="'.$topLeft.'" activePane="bottomRight" state="frozen"/><selection pane="bottomRight" activeCell="'.$topLeft.'" sqref="'.$topLeft.'"/>'
            : '<pane ySplit="'.$headerRow.'" topLeftCell="'.$topLeft.'" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft" activeCell="'.$topLeft.'" sqref="'.$topLeft.'"/>';
        $filter = '$A$'.$headerRow.':$'.self::column($last).'$'.max($headerRow, $lastRow);

        // Calibri is Excel's own default, so the sheet opens in the font Excel users expect.
        $font = fn (string $extra, int $size, string $color = '') => '<font>'.$extra.'<sz val="'.$size.'"/>'.($color === '' ? '' : '<color rgb="FF'.$color.'"/>').'<name val="Calibri"/><family val="2"/></font>';
        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00;-#,##0.00;&quot;–&quot;"/></numFmts>'
            .'<fonts count="5">'.$font('', 10).$font('<b/>', 10).$font('<b/>', 16, '1F1E1A').$font('<b/>', 12, '3D3C37').$font('', 10, '6B6A64').'</fonts>'
            .'<fills count="'.count($fills).'">'.implode('', $fills).'</fills>'
            .'<borders count="4"><border><left/><right/><top/><bottom/><diagonal/></border>'
            .'<border><left/><right/><top/><bottom style="thin"><color rgb="FF8A877E"/></bottom><diagonal/></border>'
            .'<border><left/><right/><top/><bottom style="thin"><color rgb="FFE4E1D8"/></bottom><diagonal/></border>'
            .'<border><left/><right/><top style="thin"><color rgb="FF1F1E1A"/></top><bottom style="double"><color rgb="FF1F1E1A"/></bottom><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="'.count($xfs).'">'.implode('', $xfs).'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';

        $sheet = '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            .'<sheetViews><sheetView workbookViewId="0" showGridLines="0">'.$pane.'</sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="16" customHeight="1"/>'
            .'<cols>'.$cols.'</cols><sheetData>'.implode('', $xmlRows).'</sheetData>'
            .'<autoFilter ref="'.str_replace('$', '', $filter).'"/>'
            .($merges === [] ? '' : '<mergeCells count="'.count($merges).'">'.implode('', $merges).'</mergeCells>')
            .'<printOptions horizontalCentered="1"/>'
            .'<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.6" header="0.3" footer="0.3"/>'
            .'<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
            .'<headerFooter><oddFooter>&amp;C'.self::escape($footer).'</oddFooter></headerFooter>';

        return self::package($sheetName, $styles, $sheet, '$'.$groupRow.':$'.$headerRow, $filter);
    }

    /**
     * One row where $style(column, value) picks each cell's style index. Numbers are numeric
     * cells, text inline strings. A null cell is written empty with its style when $keepEmpty,
     * so shading and rules stay continuous, and left out otherwise.
     *
     * @param  array<int, string|int|float|null>  $cells
     * @param  callable(int, string|int|float|null): int  $style
     */
    private static function styledRow(int $number, array $cells, callable $style, bool $keepEmpty = true, string $rowAttributes = ''): string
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

        return '<row r="'.$number.'"'.$rowAttributes.'>'.$xml.'</row>';
    }

    /**
     * Zip one sheet into a workbook in a temp file and return its path. $sheet is the worksheet's
     * inner XML; $printRows (e.g. "$4:$5") repeats those rows at the top of each printed page;
     * $filterRange is the sheet's autoFilter range, which Excel also wants as a hidden name.
     */
    private static function package(string $sheetName, string $styles, string $sheet, ?string $printRows = null, ?string $filterRange = null): string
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
        $quoted = '\''.str_replace('&apos;', '&apos;&apos;', $name).'\'';
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="'.$name.'" sheetId="1" r:id="rId1"/></sheets>'
            .($printRows === null && $filterRange === null ? '' : '<definedNames>'
                .($filterRange === null ? '' : '<definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">'.$quoted.'!'.$filterRange.'</definedName>')
                .($printRows === null ? '' : '<definedName name="_xlnm.Print_Titles" localSheetId="0">'.$quoted.'!'.$printRows.'</definedName>')
                .'</definedNames>')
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
