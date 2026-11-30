<?php

declare(strict_types=1);

namespace LeKoala\Baresheet\Tests;

use LeKoala\Baresheet\Baresheet;
use LeKoala\Baresheet\CsvReader;
use LeKoala\Baresheet\OdsReader;
use LeKoala\Baresheet\Options;
use LeKoala\Baresheet\XlsxReader;
use PHPUnit\Framework\Attributes\DataProvider;

class ColumnsTest extends TestCase
{
    public static function spreadsheetFormats(): iterable
    {
        yield 'CSV' => ['csv', ''];
        yield 'XLSX' => ['xlsx', ''];
        yield 'ODS' => ['ods', null];
    }

    #[DataProvider('spreadsheetFormats')]
    public function testColumnSelectionKeepsRowsWithValuesOutsideTheSelection(string $format, ?string $blank): void
    {
        $rows = [['id', 'email'], ['1', null], [], ['2', 'john@example.com']];
        $contents = Baresheet::writeString($rows, $format);
        $options = new Options(assoc: true, columns: ['email'], skipEmptyLines: true, stringifyValues: false);

        $data = iterator_to_array(Baresheet::readString($contents, $format, $options));

        self::assertSame([['email' => $blank], ['email' => 'john@example.com']], $data);
    }

    public function testCsvColumnsSelectAssoc(): void
    {
        $tempFile = $this->tempFile('csv');
        file_put_contents($tempFile, "email,name,age,city\njohn@example.com,John,25,NYC\n");

        $reader = new CsvReader(new Options(
            assoc: true,
            columns: ['name', 'email'],
        ));
        $data = iterator_to_array($reader->readFile($tempFile));

        self::assertCount(1, $data);
        self::assertSame(['name' => 'John', 'email' => 'john@example.com'], $data[0]);

        unlink($tempFile);
    }

    public function testCsvColumnsReorderAssoc(): void
    {
        $tempFile = $this->tempFile('csv');
        file_put_contents($tempFile, "email,name,age\njohn@example.com,John,25\n");

        $reader = new CsvReader(new Options(
            assoc: true,
            columns: ['age', 'email', 'name'],
        ));
        $data = iterator_to_array($reader->readFile($tempFile));

        self::assertCount(1, $data);
        self::assertSame(['age' => '25', 'email' => 'john@example.com', 'name' => 'John'], $data[0]);

        unlink($tempFile);
    }

    public function testCsvColumnsSelectPlain(): void
    {
        $tempFile = $this->tempFile('csv');
        file_put_contents($tempFile, "john@example.com,John,25\n"); // No header row

        $reader = new CsvReader(new Options(
            assoc: false,
            headers: ['email', 'name', 'age'],
            columns: ['name', 'email'],
        ));
        $data = iterator_to_array($reader->readFile($tempFile));

        self::assertCount(1, $data);
        self::assertSame(['John', 'john@example.com'], $data[0]);

        unlink($tempFile);
    }

    public function testCsvColumnsMissingThrows(): void
    {
        $tempFile = $this->tempFile('csv');
        file_put_contents($tempFile, "email,name\njohn@example.com,John\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing required columns: missing_column');

        $reader = new CsvReader(new Options(
            assoc: true,
            columns: ['email', 'missing_column'],
        ));
        iterator_to_array($reader->readFile($tempFile));

        unlink($tempFile);
    }

    public function testCsvColumnsEmptyArrayReturnsAll(): void
    {
        $tempFile = $this->tempFile('csv');
        file_put_contents($tempFile, "email,name,age\njohn@example.com,John,25\n");

        $reader = new CsvReader(new Options(
            assoc: true,
            columns: [],
        ));
        $data = iterator_to_array($reader->readFile($tempFile));

        self::assertCount(1, $data);
        self::assertSame(['email' => 'john@example.com', 'name' => 'John', 'age' => '25'], $data[0]);

        unlink($tempFile);
    }

    public function testXlsxColumnsSelectAssoc(): void
    {
        $tempFile = $this->tempFile('xlsx');
        Baresheet::write([
            ['email' => 'john@example.com', 'name' => 'John', 'age' => 25],
        ], $tempFile);

        $reader = new XlsxReader(new Options(
            assoc: true,
            columns: ['name', 'email'],
        ));
        $data = iterator_to_array($reader->readFile($tempFile));

        self::assertCount(1, $data);
        self::assertSame(['name' => 'John', 'email' => 'john@example.com'], $data[0]);

        unlink($tempFile);
    }

    public function testXlsxColumnsReorderAssoc(): void
    {
        $tempFile = $this->tempFile('xlsx');
        Baresheet::write([
            ['email' => 'john@example.com', 'name' => 'John', 'age' => 25],
        ], $tempFile);

        $reader = new XlsxReader(new Options(
            assoc: true,
            columns: ['age', 'name'],
        ));
        $data = iterator_to_array($reader->readFile($tempFile));

        self::assertCount(1, $data);
        self::assertSame(['age' => 25, 'name' => 'John'], $data[0]);

        unlink($tempFile);
    }

    public function testOdsColumnsSelectAssoc(): void
    {
        $tempFile = $this->tempFile('ods');
        Baresheet::write([
            ['email' => 'john@example.com', 'name' => 'John', 'age' => 25],
        ], $tempFile);

        $reader = new OdsReader(new Options(
            assoc: true,
            columns: ['name', 'email'],
        ));
        $data = iterator_to_array($reader->readFile($tempFile));

        self::assertCount(1, $data);
        self::assertSame(['name' => 'John', 'email' => 'john@example.com'], $data[0]);

        unlink($tempFile);
    }

    public function testOdsColumnsReorderAssoc(): void
    {
        $tempFile = $this->tempFile('ods');
        Baresheet::write([
            ['email' => 'john@example.com', 'name' => 'John', 'age' => 25],
        ], $tempFile);

        $reader = new OdsReader(new Options(
            assoc: true,
            columns: ['age', 'email'],
        ));
        $data = iterator_to_array($reader->readFile($tempFile));

        self::assertCount(1, $data);
        self::assertSame(['age' => 25, 'email' => 'john@example.com'], $data[0]);

        unlink($tempFile);
    }

    public function testBaresheetFacadeWithColumns(): void
    {
        $tempFile = $this->tempFile('csv');
        file_put_contents($tempFile, "email,name,age\njohn@example.com,John,25\n");

        $opts = new Options(assoc: true, columns: ['name', 'email']);
        $data = iterator_to_array(Baresheet::read($tempFile, $opts));

        self::assertCount(1, $data);
        self::assertSame(['name' => 'John', 'email' => 'john@example.com'], $data[0]);

        unlink($tempFile);
    }

    public function testColumnsWithLimit(): void
    {
        $tempFile = $this->tempFile('csv');
        file_put_contents($tempFile, "email,name\na@b.com,Alice\nc@d.com,Charlie\ne@f.com,Eve\n");

        $reader = new CsvReader(new Options(
            assoc: true,
            columns: ['name'],
            limit: 2,
        ));
        $data = iterator_to_array($reader->readFile($tempFile));

        self::assertCount(2, $data);
        self::assertSame(['name' => 'Alice'], $data[0]);
        self::assertSame(['name' => 'Charlie'], $data[1]);

        unlink($tempFile);
    }

    public function testColumnsWithOffset(): void
    {
        $tempFile = $this->tempFile('csv');
        file_put_contents($tempFile, "email,name\na@b.com,Alice\nc@d.com,Charlie\ne@f.com,Eve\n");

        $reader = new CsvReader(new Options(
            assoc: true,
            columns: ['name'],
            offset: 1,
            limit: 1,
        ));
        $data = iterator_to_array($reader->readFile($tempFile));

        self::assertCount(1, $data);
        self::assertSame(['name' => 'Charlie'], $data[0]);

        unlink($tempFile);
    }

    // ─── Injected headers (file without header row) ───────────────

    public function testCsvHeadersInjectedAssoc(): void
    {
        $tempFile = $this->tempFile('csv');
        file_put_contents($tempFile, "1,john,john@example.com\n2,jane,jane@example.com\n");

        $reader = new CsvReader(new Options(
            assoc: true,
            headers: ['id', 'name', 'email'],
        ));
        $data = iterator_to_array($reader->readFile($tempFile));

        self::assertCount(2, $data);
        self::assertSame(['id' => '1', 'name' => 'john', 'email' => 'john@example.com'], $data[0]);
        self::assertSame(['id' => '2', 'name' => 'jane', 'email' => 'jane@example.com'], $data[1]);

        unlink($tempFile);
    }

    public function testCsvHeadersInjectedAssocColumns(): void
    {
        $tempFile = $this->tempFile('csv');
        file_put_contents($tempFile, "1,john,john@example.com\n");

        $reader = new CsvReader(new Options(
            assoc: true,
            headers: ['id', 'name', 'email'],
            columns: ['name', 'id'],
        ));
        $data = iterator_to_array($reader->readFile($tempFile));

        self::assertCount(1, $data);
        self::assertSame(['name' => 'john', 'id' => '1'], $data[0]);

        unlink($tempFile);
    }

    public function testCsvHeadersInjectedAssocRequiredColumns(): void
    {
        $tempFile = $this->tempFile('csv');
        file_put_contents($tempFile, "1,john,john@example.com\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing required columns: missing_column');

        $reader = new CsvReader(new Options(
            assoc: true,
            headers: ['id', 'name', 'email'],
            requiredColumns: ['id', 'missing_column'],
        ));
        iterator_to_array($reader->readFile($tempFile));

        unlink($tempFile);
    }

    public function testCsvHeadersInjectedAssocStrictMismatch(): void
    {
        $tempFile = $this->tempFile('csv');
        // 3 headers but only 2 fields on data row
        file_put_contents($tempFile, "1,john\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('has 2 columns, expected 3');

        $reader = new CsvReader(new Options(
            assoc: true,
            strict: true,
            headers: ['id', 'name', 'email'],
        ));
        iterator_to_array($reader->readFile($tempFile));

        unlink($tempFile);
    }

    public function testXlsxHeadersInjectedAssoc(): void
    {
        $tempFile = $this->tempFile('xlsx');
        // Write data without header row
        Baresheet::write([
            [1, 'john', 'john@example.com'],
            [2, 'jane', 'jane@example.com'],
        ], $tempFile);

        $reader = new XlsxReader(new Options(
            assoc: true,
            headers: ['id', 'name', 'email'],
        ));
        $data = iterator_to_array($reader->readFile($tempFile));

        self::assertCount(2, $data);
        self::assertSame(['id' => 1, 'name' => 'john', 'email' => 'john@example.com'], $data[0]);
        self::assertSame(['id' => 2, 'name' => 'jane', 'email' => 'jane@example.com'], $data[1]);

        unlink($tempFile);
    }

    public function testOdsHeadersInjectedAssoc(): void
    {
        $tempFile = $this->tempFile('ods');
        Baresheet::write([
            [1, 'john', 'john@example.com'],
        ], $tempFile);

        $reader = new OdsReader(new Options(
            assoc: true,
            headers: ['id', 'name', 'email'],
        ));
        $data = iterator_to_array($reader->readFile($tempFile));

        self::assertCount(1, $data);
        self::assertSame(['id' => 1, 'name' => 'john', 'email' => 'john@example.com'], $data[0]);

        unlink($tempFile);
    }
}
