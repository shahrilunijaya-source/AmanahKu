<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Xlsx;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;
use ZipArchive;

/** Xlsx::read, the reader for uploaded workbooks. */
class XlsxReadTest extends TestCase
{
    /**
     * Hand-built workbook, the way Excel saves one: shared strings, a date style, optional
     * 1904 date system and an optional namespace prefix. Cells: string → shared string,
     * float → number, ['date' => serial] → date-formatted number, ['f' => formula, 'v' => cached] → formula.
     *
     * @param  array<int, list<mixed>>  $rows
     * @param  array{date1904?: bool, prefix?: string, extraSheetXml?: string}  $opts
     */
    public static function build(array $rows, array $opts = []): string
    {
        $p = isset($opts['prefix']) ? $opts['prefix'].':' : '';
        $nsAttr = isset($opts['prefix']) ? 'xmlns:'.$opts['prefix'] : 'xmlns';
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $strings = [];
        $xmlRows = '';
        foreach ($rows as $r => $cells) {
            $xmlRows .= '<'.$p.'row r="'.($r + 1).'">';
            foreach ($cells as $c => $value) {
                $ref = chr(65 + $c).($r + 1);
                $xmlRows .= match (true) {
                    $value === null => '',
                    is_string($value) => '<'.$p.'c r="'.$ref.'" t="s"><'.$p.'v>'.(array_push($strings, $value) - 1).'</'.$p.'v></'.$p.'c>',
                    is_array($value) && isset($value['date']) => '<'.$p.'c r="'.$ref.'" s="1"><'.$p.'v>'.$value['date'].'</'.$p.'v></'.$p.'c>',
                    is_array($value) && isset($value['f']) => '<'.$p.'c r="'.$ref.'" t="str"><'.$p.'f>'.$value['f'].'</'.$p.'f><'.$p.'v>'.$value['v'].'</'.$p.'v></'.$p.'c>',
                    default => '<'.$p.'c r="'.$ref.'"><'.$p.'v>'.$value.'</'.$p.'v></'.$p.'c>',
                };
            }
            $xmlRows .= '</'.$p.'row>';
        }
        $sst = implode('', array_map(fn (string $s) => '<'.$p.'si><'.$p.'t>'.htmlspecialchars($s, ENT_XML1).'</'.$p.'t></'.$p.'si>', $strings));

        $path = (string) tempnam(sys_get_temp_dir(), 'xlsxtest');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><'.$p.'workbook '.$nsAttr.'="'.$main.'" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .(($opts['date1904'] ?? false) ? '<'.$p.'workbookPr date1904="1"/>' : '')
            .'<'.$p.'sheets><'.$p.'sheet name="Data" sheetId="1" r:id="rId7"/></'.$p.'sheets></'.$p.'workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId7" Type="worksheet" Target="worksheets/data.xml"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><'.$p.'sst '.$nsAttr.'="'.$main.'">'.$sst.'</'.$p.'sst>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0"?><'.$p.'styleSheet '.$nsAttr.'="'.$main.'"><'.$p.'numFmts><'.$p.'numFmt numFmtId="164" formatCode="dd/mm/yyyy"/></'.$p.'numFmts>'
            .'<'.$p.'cellXfs><'.$p.'xf numFmtId="0"/><'.$p.'xf numFmtId="164"/></'.$p.'cellXfs></'.$p.'styleSheet>');
        $zip->addFromString('xl/worksheets/data.xml', ($opts['extraSheetXml'] ?? '').'<'.$p.'worksheet '.$nsAttr.'="'.$main.'"><'.$p.'sheetData>'.$xmlRows.'</'.$p.'sheetData></'.$p.'worksheet>');
        $zip->close();

        return $path;
    }

    public function test_reads_shared_strings_numbers_dates_and_formulas(): void
    {
        $path = self::build([
            ['Name', 'Count', 'Joined', 'Formula'],
            ['Adibah', 12.0, ['date' => 43419], ['f' => 'CONCAT(A2,"x")', 'v' => 'Adibahx']],
            [],
            [null, null, ['date' => 45292.75]],
        ]);

        $rows = Xlsx::read($path, 100);

        $this->assertSame(['Name', 'Count', 'Joined', 'Formula'], $rows[1]);
        $this->assertSame('Adibah', $rows[2][0]);
        $this->assertSame(12.0, $rows[2][1]);
        $this->assertInstanceOf(DateTimeImmutable::class, $rows[2][2]);
        $this->assertSame('2018-11-15', $rows[2][2]->format('Y-m-d'));
        $this->assertSame('Adibahx', $rows[2][3]);
        $this->assertSame([], $rows[3]);
        // Time part dropped; keyed by column, so C stays index 2.
        $this->assertSame('2024-01-01', $rows[4][2]->format('Y-m-d'));
    }

    public function test_1904_date_system_and_prefixed_namespaces(): void
    {
        $rows = Xlsx::read(self::build([['x', ['date' => 41957]]], ['date1904' => true, 'prefix' => 'x']), 10);

        $this->assertSame('x', $rows[1][0]);
        $this->assertSame('2018-11-15', $rows[1][1]->format('Y-m-d'));
    }

    public function test_round_trips_the_house_writer(): void
    {
        $rows = Xlsx::read(Xlsx::write('Sheet', ['ID', 'Name'], [[7, 'Ali bin Ahmad'], [8, '0012']]), 10);

        $this->assertSame([['ID', 'Name'], [7.0, 'Ali bin Ahmad'], [8.0, '0012']], array_values($rows));
    }

    public function test_refuses_a_doctype_so_no_entity_is_expanded(): void
    {
        $path = self::build([['a']], ['extraSheetXml' => '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]>']);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('not a valid Excel workbook');
        Xlsx::read($path, 10);
    }

    public function test_refuses_a_file_that_is_not_a_workbook(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'xlsxtest');
        file_put_contents($path, "name,joined\nAli,01/01/2020\n");

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('not a valid Excel workbook');
        Xlsx::read($path, 10);
    }

    public function test_refuses_more_rows_than_the_cap(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('more than 2 rows');
        Xlsx::read(self::build([['a'], ['b'], ['c']]), 2);
    }

    public function test_refuses_a_part_over_the_uncompressed_cap(): void
    {
        // Compresses to a few KB, inflates past MAX_PART_BYTES: refused before parsing.
        $path = self::build([['a']], ['extraSheetXml' => '<!--'.str_repeat('A', Xlsx::MAX_PART_BYTES).'-->']);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('too large');
        Xlsx::read($path, 10);
    }

    public function test_refuses_a_utf16_part_that_could_hide_a_doctype(): void
    {
        $xml = mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE x [<!ENTITY e "boom">]><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData/></worksheet>', 'UTF-16LE', 'UTF-8');
        $path = self::build([['a']]);
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('xl/worksheets/data.xml', "\xFF\xFE".$xml);
        $zip->close();

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('not a valid Excel workbook');
        Xlsx::read($path, 10);
    }

    public function test_text_columns_and_blank_rows_round_trip_without_counting_against_the_cap(): void
    {
        $path = Xlsx::write('Sheet', ['ID', 'New'], [[7, null], [8, '05/11/2018']], textColumns: [1], blankRows: 5);

        $zip = new ZipArchive;
        $zip->open($path);
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertStringContainsString('<c r="B2" s="4"/>', $sheet);
        $this->assertStringContainsString('<c r="B7" s="4"/>', $sheet);
        $this->assertStringContainsString('<c r="B3" t="inlineStr" s="4">', $sheet);

        // 8 rows in the sheet, 3 with a value: within a cap of 3.
        $rows = Xlsx::read($path, 3);
        $this->assertSame([1 => ['ID', 'New'], 2 => [7.0], 3 => [8.0, '05/11/2018']], array_filter($rows));
        $this->assertCount(8, $rows);
    }
}
