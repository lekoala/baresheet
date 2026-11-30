<?php

declare(strict_types=1);

namespace LeKoala\Baresheet\Tests;

use DateTimeImmutable;
use LeKoala\Baresheet\Baresheet;
use LeKoala\Baresheet\Exception\InvalidDocumentException;
use LeKoala\Baresheet\Options;
use LeKoala\Baresheet\XlsxReader;
use LeKoala\Baresheet\XlsxWriter;
use PHPUnit\Framework\Attributes\DataProvider;

class XlsxTest extends TestCase
{
    public function testReadString(): void
    {
        $reader = new XlsxReader();
        $contents = file_get_contents(__DIR__ . '/data/basic.xlsx');
        self::assertIsString($contents);
        /** @var array<array<mixed>> $data */
        $data = iterator_to_array($reader->readString((string) $contents));
        self::assertCount(1, $data);
        self::assertCount(3, $data[0]);
        self::assertEquals('john', $data[0][0]);

        // Test with options using header.xlsx for assoc
        $contentsHeader = file_get_contents(__DIR__ . '/data/header.xlsx');
        $options = new Options();
        $options->assoc = true;
        $options->applyTo($reader);
        /** @var array<array<string, mixed>> $dataAssoc */
        $dataAssoc = iterator_to_array($reader->readString((string) $contentsHeader));
        self::assertTrue($reader->assoc);
        self::assertNotEmpty($dataAssoc);
        self::assertArrayHasKey('email', $dataAssoc[0]);
    }

    public function testReadXlsxFromFile(): void
    {
        $reader = new XlsxReader();
        /** @var array<array<mixed>> $data */
        $data = iterator_to_array($reader->readFile(__DIR__ . '/data/basic.xlsx'));
        self::assertCount(1, $data);
        self::assertCount(3, $data[0]);
    }

    public function testReadGoogleSheetsExport(): void
    {
        $file = __DIR__ . '/data/iris-google-doc.xlsx';
        $rows = iterator_to_array(Baresheet::read($file, new Options(limit: 2, stringifyValues: false)));
        self::assertSame(
            [
                ['Sepal.Length', 'Sepal.Width', 'Petal.Length', 'Petal.Width', 'Species'],
                [5.1,            3.5,           1.4,            0.2,           'setosa'],
            ],
            $rows,
        );

        $csv = Baresheet::writeString($rows, 'csv');
        self::assertSame(
            iterator_to_array(Baresheet::readString($csv, 'csv')),
            iterator_to_array(Baresheet::read($file, new Options(limit: 2, stringifyValues: true))),
        );
    }

    public function testReadDateXlsx(): void
    {
        $reader = new XlsxReader(new Options(assoc: true, stringifyValues: true));
        $data = iterator_to_array($reader->readFile(__DIR__ . '/data/date.xlsx'));

        $arr = array_values($data);
        $firstRow = $arr[0];
        self::assertEquals('2016-10-14', $firstRow['BirthDate']);
        self::assertEquals('2025-01-01 10:00:00', $firstRow['Created']);
        self::assertEquals('10:00:00', $firstRow['BestTime']);

        // Test that it works even for silly dates
        self::assertEquals('1545-01-15', $arr[1]['BirthDate']);
        self::assertEquals('2955-12-10', $arr[2]['BirthDate']);
        self::assertEquals('1242-09-16', $arr[3]['BirthDate']);
        self::assertEquals('1742-09-16', $arr[4]['BirthDate']);
        self::assertEquals('1900-09-16', $arr[5]['BirthDate']);
        self::assertEquals('1899-09-16', $arr[6]['BirthDate']);
        self::assertEquals('4111-09-16', $arr[7]['BirthDate']);
        self::assertTrue('' === $arr[8]['BirthDate']); // it has no t attribute so it is simply a string

        // Invalid dates are treated as strings
        self::assertEquals('00/00/0000', $arr[9]['BirthDate']);
    }

    public function testReadDurationXlsx(): void
    {
        $reader = new XlsxReader(new Options(assoc: true, stringifyValues: true));
        $data = iterator_to_array($reader->readFile(__DIR__ . '/data/duration.xlsx'));

        self::assertCount(3, $data);

        $row1 = [
            'Title' => 'My title',
            'Date' => '2020-09-24',
            'Start' => '08:00',
            'Duration' => '610',
            'Names' => '',
            'Boolean' => '1',
            'Extra column' => '',
        ];
        self::assertEquals($row1, $data[0]);

        $row3 = [
            'Title' => '',
            'Date' => '2020-10-07',
            'Start' => '16:20',
            'Duration' => '40',
            'Names' => 'smith, john',
            'Boolean' => '0',
            'Extra column' => 'My title',
        ];
        self::assertEquals($row3, $data[2]);
    }

    public function testReadDurationZeroXlsx(): void
    {
        $reader = new XlsxReader(new Options(assoc: true, stringifyValues: true));
        $data = iterator_to_array($reader->readFile(__DIR__ . '/data/duration-zero.xlsx'));

        self::assertCount(2, $data);

        $row1 = [
            'Title' => 'My Title',
            'Date' => '2020-09-24',
            'Start' => '08:00',
            'Duration' => '610',
            'Names' => '',
            'Boolean' => '1',
            'Extra Title' => '',
        ];
        self::assertEquals($row1, $data[0]);
    }

    public function testReadEmptyColXlsx(): void
    {
        $reader = new XlsxReader();
        $reader->assoc = true;
        $data = iterator_to_array($reader->readFile(__DIR__ . '/data/empty-col.xlsx'));

        self::assertEquals(
            [
                [
                    'col1' => 'v1',
                    'col2' => 'v2',
                    'col3' => null,
                    'col4' => 'v4',
                ],
                [
                    'col1' => 'v1',
                    'col2' => null,
                    'col3' => null,
                    'col4' => 'v4',
                ],
                [
                    'col1' => null,
                    'col2' => 'v2',
                    'col3' => 'v3',
                    'col4' => null,
                ],
            ],
            $data,
        );
    }

    public function testReadEmptyCol2Xlsx(): void
    {
        $reader = new XlsxReader();
        $reader->assoc = true;
        $data = iterator_to_array($reader->readFile(__DIR__ . '/data/empty-col-2.xlsx'));

        self::assertEquals(
            [
                [
                    'col1' => 'v1',
                    'col2' => 'v2',
                    'col3' => null,
                    'col4' => 'v4',
                    'col5' => null,
                    'col6' => null,
                    'col7' => null,
                ],
                [
                    'col1' => 'v1',
                    'col2' => null,
                    'col3' => null,
                    'col4' => 'v4',
                    'col5' => null,
                    'col6' => null,
                    'col7' => null,
                ],
                [
                    'col1' => null,
                    'col2' => 'v2',
                    'col3' => 'v3',
                    'col4' => null,
                    'col5' => null,
                    'col6' => null,
                    'col7' => null,
                ],
            ],
            $data,
        );
    }

    public function testReadEmptyXlsx(): void
    {
        $reader = new XlsxReader();
        $data = iterator_to_array($reader->readFile(__DIR__ . '/data/empty.xlsx'));
        self::assertCount(0, $data);
    }

    public function testReadLargeXlsx(): void
    {
        $reader = new XlsxReader();
        $data = iterator_to_array($reader->readFile(__DIR__ . '/data/large.xlsx'));
        self::assertGreaterThan(100, count($data));
    }

    public function testReadMultisheetXlsx(): void
    {
        $reader = new XlsxReader();
        $data = iterator_to_array($reader->readFile(__DIR__ . '/data/multisheet.xlsx'));
        self::assertNotEmpty($data);
    }

    public function testReadDemoTmpFileXlsx(): void
    {
        $reader = new XlsxReader();
        $data = iterator_to_array($reader->readFile(__DIR__ . '/data/demo-tmp-file.xlsx'));
        $decodedString = json_encode($data);
        self::assertStringContainsString('john.doe@example.com', $decodedString);
    }

    public function testReadXlsxAssoc(): void
    {
        $reader = new XlsxReader();
        (new Options(assoc: true))->applyTo($reader);
        $data = iterator_to_array($reader->readFile(__DIR__ . '/data/header.xlsx'));
        self::assertNotEmpty($data);
        self::assertArrayHasKey('email', $data[0]);
    }

    public function testWriteXlsxToFile(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $result = $writer->writeFile([
            ['john', 'doe', 'john.doe@example.com'],
        ], $tempFile);

        self::assertTrue($result);
        self::assertTrue(is_file($tempFile));

        $reader = new XlsxReader();
        $readBack = iterator_to_array($reader->readFile($tempFile));
        self::assertCount(1, $readBack);
        self::assertCount(3, $readBack[0]);

        unlink($tempFile);
    }

    public function testWriteXlsxToString(): void
    {
        $writer = new XlsxWriter();
        $output = $writer->writeString([
            ['john', 'doe', 'john.doe@example.com'],
        ]);

        self::assertStringContainsString('[Content_Types].xml', $output);
    }

    public function testXlsxRoundTrip(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $original = [
            ['John Doe', 'john@example.com', '42'],
            ['Jane Doe', 'jane@example.com', '99'],
        ];

        $writer->writeFile($original, $tempFile);

        $reader = new XlsxReader();
        $readBack = iterator_to_array($reader->readFile($tempFile));
        self::assertCount(2, $readBack);
        self::assertEquals('John Doe', $readBack[0][0]);
        self::assertEquals('john@example.com', $readBack[0][1]);

        unlink($tempFile);
    }

    public function testXlsxRoundTripPreservesEmojiAndScientificNotation(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $original = [
            ['type',           'value'],
            ['emoji',          'Hello 😀🎉👍'],
            ['scientific',     '1.23E+5'],
            ['scientific_neg', '-4.56e-3'],
            ['multiline',      "line 1\nline 2\nline 3"],
            ['leading_zero',   '007'],
        ];

        $writer->writeFile($original, $tempFile);

        $reader = new XlsxReader();
        $readBack = iterator_to_array($reader->readFile($tempFile));
        self::assertCount(6, $readBack);
        self::assertSame('type', $readBack[0][0]);
        self::assertSame('Hello 😀🎉👍', $readBack[1][1]);
        self::assertSame('1.23E+5', $readBack[2][1]);
        self::assertSame('-4.56e-3', $readBack[3][1]);
        self::assertSame("line 1\nline 2\nline 3", $readBack[4][1]);
        self::assertSame('007', $readBack[5][1]);

        unlink($tempFile);
    }

    public function testXlsxBooleanRoundTrip(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->writeFile([
            ['name', 'active'],
            ['Alice', true],
            ['Bob', false],
        ], $tempFile);

        $reader = new XlsxReader();
        $readBack = iterator_to_array($reader->readFile($tempFile));
        self::assertSame(
            [
                ['name', 'active'],
                ['Alice', true],
                ['Bob', false],
            ],
            $readBack,
        );

        unlink($tempFile);
    }

    public function testXlsxLongNumericStringsStayText(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $longId = '12345678901234567890';
        $writer->writeFile([
            ['id'],
            [$longId],
        ], $tempFile);

        $zip = new \ZipArchive();
        $zip->open($tempFile);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        self::assertIsString($sheet);
        // 20-digit IDs must be written as text, not numeric, or Excel silently truncates them
        self::assertStringContainsString('t="inlineStr"', $sheet);
        self::assertStringNotContainsString('t="n"', $sheet);

        $reader = new XlsxReader();
        $readBack = iterator_to_array($reader->readFile($tempFile));
        self::assertSame([['id'], [$longId]], $readBack);

        unlink($tempFile);
    }

    public function testWriteWithCreator(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->meta = new \LeKoala\Baresheet\Meta(creator: 'TestApp');
        $writer->writeFile([['hello']], $tempFile);

        $reader = new XlsxReader();
        $data = iterator_to_array($reader->readFile($tempFile));
        self::assertCount(1, $data);
        self::assertEquals('hello', $data[0][0]);

        unlink($tempFile);
    }

    public function testWriteWithNumericValues(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->writeFile([
            ['42', '3.14', '0', '007', 'text'],
        ], $tempFile);

        $reader = new XlsxReader();
        $data = iterator_to_array($reader->readFile($tempFile));
        self::assertEquals('42', $data[0][0]);
        self::assertEquals('3.14', $data[0][1]);
        self::assertEquals('0', $data[0][2]);
        self::assertEquals('007', $data[0][3]);
        self::assertEquals('text', $data[0][4]);

        unlink($tempFile);
    }

    public function testDateTimeSupport(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $dt = new \DateTime('2024-01-15 10:30:00');
        $writer->writeFile([[$dt, 'label']], $tempFile);

        $reader = new XlsxReader();
        $data = iterator_to_array($reader->readFile($tempFile));
        self::assertCount(1, $data);
        self::assertInstanceOf(DateTimeImmutable::class, $data[0][0]);
        self::assertSame('2024-01-15 10:30:00', $data[0][0]->format('Y-m-d H:i:s'));

        unlink($tempFile);
    }

    public function testDateDetectionRequiresDateFormatStyle(): void
    {
        $tempFile = $this->tempFile('xlsx');

        $zip = new \ZipArchive();
        $zip->open($tempFile, \ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', <<<'XML'
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
              <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
              <Default Extension="xml" ContentType="application/xml"/>
              <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
              <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
              <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
            </Types>
            XML);
        $zip->addFromString('_rels/.rels', <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
              <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
            </Relationships>
            XML);
        $zip->addFromString('xl/workbook.xml', <<<'XML'
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"
                      xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
              <sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets>
            </workbook>
            XML);
        $zip->addFromString('xl/_rels/workbook.xml.rels', <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
              <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
              <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
            </Relationships>
            XML);
        // style 0 = General, style 1 = date format
        $zip->addFromString('xl/styles.xml', <<<'XML'
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
              <numFmts count="1">
                <numFmt numFmtId="164" formatCode="yyyy-mm-dd"/>
              </numFmts>
              <cellXfs count="2">
                <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
                <xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>
              </cellXfs>
            </styleSheet>
            XML);
        $zip->addFromString('xl/worksheets/sheet1.xml', <<<'XML'
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
              <sheetData>
                <row r="1">
                  <c r="A1" t="inlineStr"><is><t>general</t></is></c>
                  <c r="B1" t="inlineStr"><is><t>date</t></is></c>
                </row>
                <row r="2">
                  <c r="A2" s="0"><v>46233</v></c>
                  <c r="B2" s="1"><v>46233</v></c>
                </row>
              </sheetData>
            </worksheet>
            XML);
        $zip->close();

        $reader = new XlsxReader();
        $data = iterator_to_array($reader->readFile($tempFile));

        // General-format serial stays a raw number; date-format serial is converted
        self::assertSame(46_233, $data[1][0]);
        self::assertInstanceOf(DateTimeImmutable::class, $data[1][1]);
        self::assertSame('2026-07-30', $data[1][1]->format('Y-m-d'));

        unlink($tempFile);
    }

    public function testAutoColumnWidths(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->autoWidth = true;
        $writer->writeFile([
            ['Short', 'A much longer string that should cause wider column'],
        ], $tempFile);

        $reader = new XlsxReader();
        $data = iterator_to_array($reader->readFile($tempFile));
        self::assertCount(1, $data);

        $zip = new \ZipArchive();
        $zip->open($tempFile);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        self::assertStringContainsString('customWidth="true"', $sheet);

        unlink($tempFile);
    }

    public function testXlsxWithEmptyValues(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->writeFile([
            ['',      'data', ''],
            ['hello', '',     'world'],
        ], $tempFile);

        $reader = new XlsxReader();
        $data = iterator_to_array($reader->readFile($tempFile));
        self::assertCount(2, $data);
        self::assertEquals('data', $data[0][1]);

        unlink($tempFile);
    }

    public function testLimitReading(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->writeFile([
            ['row1'],
            ['row2'],
            ['row3'],
            ['row4'],
            ['row5'],
        ], $tempFile);

        $reader = new XlsxReader();
        $reader->limit = 2;
        $data = iterator_to_array($reader->readFile($tempFile));
        self::assertCount(2, $data);

        unlink($tempFile);
    }

    public function testAutofilterXml(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->autofilter = 'A1:B1';
        $writer->writeFile([
            ['Name', 'Email'],
            ['John', 'john@example.com'],
        ], $tempFile);

        $zip = new \ZipArchive();
        $zip->open($tempFile);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        self::assertStringContainsString('<autoFilter ref="A1:B1"/>', $sheet);

        unlink($tempFile);
    }

    public function testSheetProtectionWithoutPasswordXml(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->sheetProtection = true;
        $writer->writeFile([['Name'], ['Jane']], $tempFile);

        $zip = new \ZipArchive();
        $zip->open($tempFile);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        self::assertStringContainsString('<sheetProtection sheet="1"/>', $sheet);
        unlink($tempFile);
    }

    public function testSheetProtectionWithPasswordXml(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->sheetProtection = 'secret';
        $writer->writeFile([['Name'], ['Jane']], $tempFile);

        $zip = new \ZipArchive();
        $zip->open($tempFile);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        self::assertStringContainsString('<sheetProtection password="DAA7" sheet="1"/>', $sheet);
        self::assertStringNotContainsString('secret', $sheet);
        unlink($tempFile);
    }

    #[DataProvider('freezePaneProvider')]
    public function testFreezePaneXml(string $freezePane, string $expectedPane): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->freezePane = $freezePane;
        $writer->writeFile([
            ['Header1', 'Header2'],
            ['Data1',   'Data2'],
        ], $tempFile);

        $zip = new \ZipArchive();
        $zip->open($tempFile);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        self::assertStringContainsString($expectedPane, $sheet);

        unlink($tempFile);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function freezePaneProvider(): array
    {
        return [
            'rows' => ['A2', '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'],
            'columns' => ['B1', '<pane xSplit="1" topLeftCell="B1" activePane="topRight" state="frozen"/>'],
            'rows and columns' => [
                'C3',
                '<pane xSplit="2" ySplit="2" topLeftCell="C3" activePane="bottomRight" state="frozen"/>',
            ],
        ];
    }

    public function testInvalidFreezePaneThrows(): void
    {
        $writer = new XlsxWriter();
        $writer->freezePane = 'A0';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid freeze pane cell reference: A0');
        $writer->writeString([['data']]);
    }

    public function testCustomSheetName(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->sheet = 'MySheet';
        $writer->writeFile([['data']], $tempFile);

        $zip = new \ZipArchive();
        $zip->open($tempFile);
        $wb = $zip->getFromName('xl/workbook.xml');
        $zip->close();
        self::assertStringContainsString('name="MySheet"', $wb);

        unlink($tempFile);
    }

    public function testBoldHeaders(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->boldHeaders = true;
        $writer->writeFile([
            ['Name', 'Email'],
            ['John', 'john@example.com'],
        ], $tempFile);

        $zip = new \ZipArchive();
        $zip->open($tempFile);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        self::assertStringContainsString('s="2"', $sheet);

        unlink($tempFile);
    }

    public function testAssocWriteDetection(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->writeFile([
            ['name' => 'John', 'email' => 'john@example.com'],
            ['name' => 'Jane', 'email' => 'jane@example.com'],
        ], $tempFile);

        $reader = new XlsxReader();
        $data = iterator_to_array($reader->readFile($tempFile));
        self::assertCount(3, $data);
        self::assertEquals('name', $data[0][0]);
        self::assertEquals('email', $data[0][1]);

        unlink($tempFile);
    }

    public function testExplicitHeaders(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->headers = ['Name', 'Email'];
        $writer->writeFile([
            ['John', 'john@example.com'],
        ], $tempFile);

        $reader = new XlsxReader();
        $data = iterator_to_array($reader->readFile($tempFile));
        self::assertCount(2, $data);
        self::assertEquals('Name', $data[0][0]);

        unlink($tempFile);
    }

    public function testGetSheetNames(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->sheet = 'Reports';
        $writer->writeFile([['data']], $tempFile);

        $names = \LeKoala\Baresheet\Spread::getSheetNames($tempFile);
        self::assertCount(1, $names);
        self::assertEquals('Reports', $names[0]);

        unlink($tempFile);
    }

    public function testReadBySheetName(): void
    {
        // Write a file with a custom sheet name, then read it back using $sheet
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->sheet = 'Data';
        $writer->writeFile([['hello']], $tempFile);

        $reader = new XlsxReader();
        $reader->sheet = 'Data';
        $data = iterator_to_array($reader->readFile($tempFile));
        self::assertCount(1, $data);
        self::assertEquals('hello', $data[0][0]);

        unlink($tempFile);
    }

    public function testOptionsPassThrough(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $opts = new Options(meta: new \LeKoala\Baresheet\Meta(creator: 'OptsCreator'), sheet: 'ViaOpts');
        $writer = new XlsxWriter();
        $opts->applyTo($writer);
        $writer->writeFile([['data']], $tempFile);

        $zip = new \ZipArchive();
        $zip->open($tempFile);
        $wb = $zip->getFromName('xl/workbook.xml');
        $zip->close();
        self::assertStringContainsString('name="ViaOpts"', $wb);

        $props = \LeKoala\Baresheet\Spread::getProperties($tempFile);
        self::assertEquals('OptsCreator', $props['meta']['creator']);

        unlink($tempFile);
    }

    public function testSkipEmptyLinesByDefault(): void
    {
        $reader = new \LeKoala\Baresheet\XlsxReader();
        // In XLSX, empty lines are usually not stored or handled by reader
        $data = iterator_to_array($reader->readFile(__DIR__ . '/data/basic.xlsx'));
        self::assertCount(1, $data);
    }

    public function testOffsetAndLimit(): void
    {
        $reader = new \LeKoala\Baresheet\XlsxReader();
        $reader->offset = 1;
        $reader->limit = 1;
        $data = iterator_to_array($reader->readFile(__DIR__ . '/data/large.xlsx'));
        self::assertCount(1, $data);
        // large.xlsx has '1' in first data row, '2' in second (which is our first after offset 1)
        self::assertEquals('2', $data[0][0]);
    }

    public function testRead1904DateXlsx(): void
    {
        $reader = new XlsxReader(new Options(stringifyValues: true));
        $data = iterator_to_array($reader->readFile(__DIR__ . '/data/date-1904.xlsx'));

        self::assertCount(2, $data);
        self::assertEquals('2019-09-02', $data[0][0]);
        self::assertEquals('2019-09-03', $data[0][1]);
        self::assertEquals('2019-09-02 22:23:00', $data[0][2]);
        self::assertEquals('1904-02-29 23:59:59', $data[1][0]);
        // Note: 1904-03-02 and 1904-03-01 11:00:00
        self::assertEquals('1904-03-02', $data[1][1]);
        self::assertEquals('1904-03-01 11:00:00', $data[1][2]);
    }

    public function testReadMultiNodeInlineStringsXlsx(): void
    {
        $reader = new XlsxReader();
        $data = iterator_to_array($reader->readFile(__DIR__ . '/data/inline-strings-multi-node.xlsx'));

        self::assertCount(1, $data);
        self::assertEquals('VALUE 1 VALUE 2 VALUE 3 VALUE 4', $data[0][0]);
        self::assertEquals('s1 - B1', $data[0][1]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('builtInFormatCodeProvider')]
    public function testGetBuiltInFormatCode(int $numFmtId, ?string $expected): void
    {
        self::assertEquals($expected, XlsxReader::getBuiltInFormatCode($numFmtId));
    }

    public static function builtInFormatCodeProvider(): array
    {
        return [
            [0, 'General'],
            [1, '0'],
            [9, '0%'],
            [14, 'm/d/yyyy'],
            [27, '[$-404]e/m/d'],
            [49, '@'],
            [59, 't0'],
            [70, 't# ??/??'],
            [999, null],
        ];
    }

    public function testIsDateTimeFormatCode(): void
    {
        // Positive cases: Standard
        self::assertTrue(XlsxReader::isDateTimeFormatCode('yyyy-mm-dd'));
        self::assertTrue(XlsxReader::isDateTimeFormatCode('dd/mm/yyyy'));
        self::assertTrue(XlsxReader::isDateTimeFormatCode('m/d/yy'));
        self::assertTrue(XlsxReader::isDateTimeFormatCode('d-mmm-yy'));
        self::assertTrue(XlsxReader::isDateTimeFormatCode('mmmm d, yyyy'));
        self::assertTrue(XlsxReader::isDateTimeFormatCode('mm/dd'));
        self::assertTrue(XlsxReader::isDateTimeFormatCode('d/m/y'));

        // Case variations
        self::assertTrue(XlsxReader::isDateTimeFormatCode('YYYY-MM-DD'));
        self::assertTrue(XlsxReader::isDateTimeFormatCode('M/D/YY'));

        // Time and Duration
        self::assertTrue(XlsxReader::isDateTimeFormatCode('h:mm'));
        self::assertTrue(XlsxReader::isDateTimeFormatCode('hh:mm:ss'));
        self::assertTrue(XlsxReader::isDateTimeFormatCode('h:mm AM/PM'));
        self::assertTrue(XlsxReader::isDateTimeFormatCode('[h]:mm:ss'));
        self::assertTrue(XlsxReader::isDateTimeFormatCode('[mm]:ss'));
        self::assertTrue(XlsxReader::isDateTimeFormatCode('h:mm:ss.000'));

        // Special patterns
        self::assertTrue(XlsxReader::isDateTimeFormatCode('e/m/d'));
        self::assertTrue(XlsxReader::isDateTimeFormatCode('[$-409]yyyy-mm-dd'));

        // Negative cases
        self::assertFalse(XlsxReader::isDateTimeFormatCode('General'));
        self::assertFalse(XlsxReader::isDateTimeFormatCode('0'));
        self::assertFalse(XlsxReader::isDateTimeFormatCode('0.00'));
        self::assertFalse(XlsxReader::isDateTimeFormatCode('#,##0'));
        self::assertFalse(XlsxReader::isDateTimeFormatCode('#,##0.00'));
        self::assertFalse(XlsxReader::isDateTimeFormatCode('0%'));
        self::assertFalse(XlsxReader::isDateTimeFormatCode('0.00E+00'));
        self::assertFalse(XlsxReader::isDateTimeFormatCode('"$"#,##0.00'));
    }

    public function testHierarchicalHeadersRoundtrip(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->headers = [
            'Info' => ['Name', 'Age'],
            'Stats' => ['Score'],
        ];
        $writer->writeFile([
            ['Alice', '30', '95'],
            ['Bob', '25', '87'],
        ], $tempFile);
        self::assertTrue(is_file($tempFile));

        $reader = new XlsxReader();
        $data = iterator_to_array($reader->readFile($tempFile));
        self::assertCount(4, $data);

        self::assertEquals('Info', $data[0][0]);
        self::assertEquals('', $data[0][1]);
        self::assertEquals('Stats', $data[0][2]);

        self::assertEquals('Name', $data[1][0]);
        self::assertEquals('Age', $data[1][1]);
        self::assertEquals('Score', $data[1][2]);

        self::assertEquals('Alice', $data[2][0]);
        self::assertEquals('30', $data[2][1]);
        self::assertEquals('95', $data[2][2]);

        self::assertEquals('Bob', $data[3][0]);
        self::assertEquals('25', $data[3][1]);
        self::assertEquals('87', $data[3][2]);

        unlink($tempFile);
    }

    public function testHierarchicalHeadersRoundtripAssoc(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->headers = [
            'Info' => ['Name', 'Age'],
            'Stats' => ['Score'],
        ];
        $writer->writeFile([
            ['Alice', '30', '95'],
            ['Bob', '25', '87'],
        ], $tempFile);

        $reader = new XlsxReader();
        $reader->assoc = true;
        $reader->headerRows = 2;
        $data = iterator_to_array($reader->readFile($tempFile));
        self::assertCount(2, $data);

        self::assertSame(['Name' => 'Alice', 'Age' => '30'], $data[0]['Info']);
        self::assertSame(['Score' => '95'], $data[0]['Stats']);

        self::assertSame(['Name' => 'Bob', 'Age' => '25'], $data[1]['Info']);
        self::assertSame(['Score' => '87'], $data[1]['Stats']);

        unlink($tempFile);
    }

    public function testHierarchicalHeadersBold(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->boldHeaders = true;
        $writer->headers = [
            'Info' => ['Name', 'Age'],
            'Stats' => ['Score'],
        ];
        $writer->writeFile([
            ['Alice', 30, 95],
        ], $tempFile);

        $zip = new \ZipArchive();
        $zip->open($tempFile);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        $row1End = strpos($sheet, '</row>');
        $row1 = substr($sheet, 0, (int) $row1End);
        self::assertStringContainsString('s="2"', $row1);

        $row2 = substr($sheet, (int) $row1End + 7);
        $row2End = strpos($row2, '</row>');
        $row2 = substr($row2, 0, (int) $row2End);
        self::assertStringContainsString('s="2"', $row2);

        $row3 = substr($sheet, (int) $row1End + 7 + (int) $row2End + 7);
        $row3End = strpos($row3, '</row>');
        $row3 = substr($row3, 0, (int) $row3End);
        self::assertStringNotContainsString('s="2"', $row3);

        unlink($tempFile);
    }

    public function testStylesXmlCleanup(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter();
        $writer->boldHeaders = true;
        $dt = new \DateTime('2024-01-15 10:30:00');
        $writer->writeFile([
            ['Name',  'Date', 'Score'],
            ['Alice', $dt,    95],
            ['Bob',   null,   87],
        ], $tempFile);

        $zip = new \ZipArchive();
        $zip->open($tempFile);
        $styles = $zip->getFromName('xl/styles.xml');
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        // numFmts: date/time/duration formats only, no redundant GENERAL
        self::assertStringContainsString('<numFmts count="3">', $styles);
        self::assertStringContainsString('numFmtId="164" formatCode="yyyy\-mm\-dd\ hh:mm:ss"', $styles);
        self::assertStringContainsString('numFmtId="165" formatCode="hh:mm:ss"', $styles);
        self::assertStringContainsString('numFmtId="166" formatCode="[h]:mm:ss"', $styles);
        self::assertStringNotContainsString('formatCode="GENERAL"', $styles);

        // cellXfs: first xf is minimal (no applyAlignment/applyProtection/alignment/protection noise)
        self::assertStringNotContainsString('applyAlignment="false"', $styles);
        self::assertStringNotContainsString('applyProtection="false"', $styles);
        self::assertStringNotContainsString('<alignment', $styles);
        self::assertStringNotContainsString('<protection', $styles);

        // cellXfs[0] uses built-in General (numFmtId="0"), not custom 164
        self::assertStringContainsString(
            '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"',
            $styles,
        );

        // cellXfs[1] (date) uses applyNumberFormat with numFmtId="164"
        self::assertStringContainsString('applyNumberFormat="true"', $styles);
        self::assertMatchesRegularExpression(
            '/<xf applyNumberFormat="true"[^>]*numFmtId="164"/',
            $styles,
        );

        // cellXfs[2] (bold) uses applyFont with fontId="1"
        self::assertMatchesRegularExpression(
            '/<xf applyFont="true"[^>]*fontId="1"/',
            $styles,
        );

        // Worksheet: bold header row uses s="2"
        $row1End = strpos($sheet, '</row>');
        $row1 = substr($sheet, 0, (int) $row1End);
        self::assertStringContainsString('s="2"', $row1);

        // Worksheet: date cell uses s="1"
        $rest = substr($sheet, (int) $row1End + 7);
        $row2End = strpos($rest, '</row>');
        $row2 = substr($rest, 0, (int) $row2End);
        self::assertStringContainsString('s="1"', $row2);

        // Roundtrip: date is preserved
        $reader = new XlsxReader();
        $data = iterator_to_array($reader->readFile($tempFile));
        self::assertCount(3, $data);
        self::assertInstanceOf(DateTimeImmutable::class, $data[1][1]);
        self::assertSame('2024-01-15', $data[1][1]->format('Y-m-d'));
        self::assertSame(95, $data[1][2]);
        self::assertSame('', $data[2][1]);
        self::assertSame(87, $data[2][2]);

        unlink($tempFile);
    }

    public function testCrossFormatChainXlsxToCsv(): void
    {
        $original = [
            ['name',  'score', 'notes'],
            ['Alice', '95',    'Hello 😀'],
            ['Bob',   '87',    "line 1\nline 2"],
            ['Carol', '42',    '1.23E+5'],
        ];

        $xlsxFile = $this->tempFile('xlsx');
        $csvFile = $this->tempFile('csv');

        Baresheet::write($original, $xlsxFile);

        $fromXlsx = iterator_to_array(Baresheet::read($xlsxFile));
        self::assertCount(4, $fromXlsx);
        self::assertSame('Hello 😀', $fromXlsx[1][2]);
        self::assertSame("line 1\nline 2", $fromXlsx[2][2]);

        Baresheet::write($fromXlsx, $csvFile);

        $fromCsv = iterator_to_array(Baresheet::read($csvFile));
        self::assertCount(4, $fromCsv);
        self::assertSame($fromXlsx, $fromCsv);
        self::assertSame('Hello 😀', $fromCsv[1][2]);
        self::assertSame("line 1\nline 2", $fromCsv[2][2]);

        unlink($xlsxFile);
        unlink($csvFile);
    }

    public function testMaxWorksheetSizeLimitXlsx(): void
    {
        $fixture = __DIR__ . '/data/basic.xlsx';

        // A tiny limit of 100 bytes should trigger an exception
        $readerTiny = new XlsxReader(new Options(maxWorksheetSize: 100));

        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('exceeds maximum allowed size');
        iterator_to_array($readerTiny->readFile($fixture));
    }

    public function testMaxWorksheetSizeUnlimitedAndSufficientLimitXlsx(): void
    {
        $fixture = __DIR__ . '/data/basic.xlsx';

        // An unlimited (null) limit should successfully parse
        $readerNull = new XlsxReader(new Options(maxWorksheetSize: null));
        $dataNull = iterator_to_array($readerNull->readFile($fixture));
        self::assertCount(1, $dataNull);

        // A large limit should successfully parse
        $readerLarge = new XlsxReader(new Options(maxWorksheetSize: 100_000));
        $dataLarge = iterator_to_array($readerLarge->readFile($fixture));
        self::assertCount(1, $dataLarge);
    }

    private function getSheetXml(string $tempFile, string $entry = 'xl/worksheets/sheet1.xml'): string
    {
        $zip = new \ZipArchive();
        $zip->open($tempFile);
        $xml = $zip->getFromName($entry);
        $zip->close();
        self::assertIsString($xml);
        return $xml;
    }

    public function testColumnWidthsEmittedWithoutAutoWidth(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter(new Options(
            columnWidths: ['A' => 20, 2 => 30.5],
        ));
        $writer->writeFile([['a', 'b', 'c']], $tempFile);

        $sheet = $this->getSheetXml($tempFile);
        self::assertStringContainsString('<col min="1" max="1" width="20" customWidth="true"/>', $sheet);
        self::assertStringContainsString('<col min="3" max="3" width="30.5" customWidth="true"/>', $sheet);
        unlink($tempFile);
    }

    public function testColumnWidthsOverrideAutoWidthMeasurement(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter(new Options(
            autoWidth: true,
            columnWidths: [0 => 42],
        ));
        $writer->writeFile([
            ['short', str_repeat('x', 50)],
        ], $tempFile);

        $sheet = $this->getSheetXml($tempFile);
        // Column A keeps the explicit width instead of the measured one.
        self::assertStringContainsString('<col min="1" max="1" width="42" customWidth="true"/>', $sheet);
        // Column B is still measured (50 chars -> 62.0).
        self::assertStringContainsString('<col min="2" max="2" width="62" customWidth="true"/>', $sheet);
        unlink($tempFile);
    }

    public function testAutoWidthHonoursMinAndMaxBounds(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter(new Options(
            autoWidth: true,
            minColumnWidth: 15,
            maxColumnWidth: 40,
        ));
        $writer->writeFile([
            ['x', str_repeat('y', 100)],
        ], $tempFile);

        $sheet = $this->getSheetXml($tempFile);
        // 'x' would measure ~9.2 -> clamped up to the 15 floor.
        self::assertStringContainsString('<col min="1" max="1" width="15" customWidth="true"/>', $sheet);
        // 100 chars would measure ~122 -> clamped down to the 40 cap.
        self::assertStringContainsString('<col min="2" max="2" width="40" customWidth="true"/>', $sheet);
        unlink($tempFile);
    }

    public function testPrintTitleRowsEmittedInWorkbook(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter(new Options(
            sheet: 'My Report',
            printTitleRows: '1:2',
        ));
        $writer->writeFile([['h'], ['v']], $tempFile);

        $wb = $this->getSheetXml($tempFile, 'xl/workbook.xml');
        self::assertStringContainsString(
            '<definedName name="_xlnm.Print_Titles" localSheetId="0">\'My Report\'!$1:$2</definedName>',
            $wb,
        );
        unlink($tempFile);
    }

    public function testPrintTitleRowsSingleRow(): void
    {
        $tempFile = $this->tempFile('xlsx');
        $writer = new XlsxWriter(new Options(printTitleRows: '2'));
        $writer->writeFile([['h'], ['v']], $tempFile);

        $wb = $this->getSheetXml($tempFile, 'xl/workbook.xml');
        self::assertStringContainsString("'Sheet1'!\$2:\$2", $wb);
        unlink($tempFile);
    }

    public function testWriterColumnWidthsZeroThrowsInvalidArgument(): void
    {
        $writer = new XlsxWriter();
        $writer->columnWidths = ['A' => 0];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Column width must be > 0');
        $writer->writeString([['a']]);
    }

    public function testWriterPrintTitleRowsSyntaxThrowsInvalidArgument(): void
    {
        $writer = new XlsxWriter();
        $writer->printTitleRows = 'bogus';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('printTitleRows must be a row number or range');
        $writer->writeString([['a']]);
    }
}
