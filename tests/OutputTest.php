<?php

/**
 * We declare the LeKoala\Baresheet namespace to mock header() and headers_sent()
 * so we can test HTTP header outputs without provoking "headers already sent"
 * inside PHPUnit tests in the CLI.
 */

declare(strict_types=1);

namespace LeKoala\Baresheet {
    // Global variable to capture all sent headers
    $GLOBALS['baresheet_mock_headers'] = [];

    function headers_sent(): bool
    {
        return false;
    }

    function header(string $string, bool $replace = true, int $http_response_code = 0): void
    {
        $GLOBALS['baresheet_mock_headers'][] = $string;
    }
}

// Spread::outputHeaders() delegates to the Internal namespace, which resolves
// its own header()/headers_sent() calls; the mock must cover it too.
namespace LeKoala\Baresheet\Internal {
    function headers_sent(): bool
    {
        return false;
    }

    function header(string $string, bool $replace = true, int $http_response_code = 0): void
    {
        $GLOBALS['baresheet_mock_headers'][] = $string;
    }
}

namespace LeKoala\Baresheet\Tests {
    use LeKoala\Baresheet\Baresheet;
    use LeKoala\Baresheet\CsvWriter;
    use LeKoala\Baresheet\OdsWriter;
    use LeKoala\Baresheet\Spread;
    use LeKoala\Baresheet\XlsxWriter;
    use PHPUnit\Framework\TestCase;

    class OutputTest extends TestCase
    {
        protected function setUp(): void
        {
            $GLOBALS['baresheet_mock_headers'] = [];
        }

        private function getMockHeaders(): array
        {
            return $GLOBALS['baresheet_mock_headers'] ?? [];
        }

        private function hasHeaderPrefix(array $headers, string $prefix): bool
        {
            foreach ($headers as $h) {
                if (str_starts_with(strtolower($h), strtolower($prefix))) {
                    return true;
                }
            }
            return false;
        }

        public function testCsvWriterOutput(): void
        {
            $writer = new CsvWriter();
            $writer->stream = false;

            ob_start();
            $writer->output([['A', 'B'], ['1', '2']], 'test.csv');
            $output = ob_get_clean();

            $this->assertNotEmpty($output);

            $headers = $this->getMockHeaders();
            $this->assertTrue($this->hasHeaderPrefix($headers, 'Content-Type: text/csv'));
            $this->assertTrue(
                $this->hasHeaderPrefix($headers, 'Content-Length:'),
                'Buffered output should have Content-Length header',
            );
        }

        public function testCsvWriterOutputStream(): void
        {
            $writer = new CsvWriter();

            ob_start();
            $writer->output([['A', 'B'], ['1', '2']], 'test.csv');
            $output = ob_get_clean();

            $this->assertNotEmpty($output);

            $headers = $this->getMockHeaders();
            $this->assertTrue($this->hasHeaderPrefix($headers, 'Content-Type: text/csv'));
            $this->assertFalse(
                $this->hasHeaderPrefix($headers, 'Content-Length:'),
                'Streamed output should not have Content-Length header',
            );
        }

        public function testXlsxWriterOutput(): void
        {
            $writer = new XlsxWriter();
            $writer->stream = false;

            ob_start();
            $writer->output([['A', 'B'], ['1', '2']], 'test.xlsx');
            $output = ob_get_clean();

            $this->assertNotEmpty($output);

            $headers = $this->getMockHeaders();
            $this->assertTrue($this->hasHeaderPrefix(
                $headers,
                'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ));
            $this->assertTrue(
                $this->hasHeaderPrefix($headers, 'Content-Length:'),
                'Buffered output should have Content-Length header',
            );
        }

        public function testXlsxWriterOutputStream(): void
        {
            $writer = new XlsxWriter();

            ob_start();
            $writer->output([['A', 'B'], ['1', '2']], 'test.xlsx');
            $output = ob_get_clean();

            $this->assertNotEmpty($output);

            $headers = $this->getMockHeaders();
            $this->assertTrue($this->hasHeaderPrefix(
                $headers,
                'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ));
            $this->assertFalse(
                $this->hasHeaderPrefix($headers, 'Content-Length:'),
                'Streamed output cannot know its length; set $stream = false to buffer and send it',
            );

            $this->assertSame(
                20,
                unpack('v', substr($output, 4, 2))[1],
                'A streamed workbook must stay on classic ZIP 2.0, never ZIP64',
            );

            $temp = tempnam(sys_get_temp_dir(), 'xlsx_stream_test_');
            $this->assertIsString($temp);
            file_put_contents($temp, $output);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($temp));
            $this->assertNotFalse($zip->getFromName('xl/worksheets/sheet1.xml'));
            $zip->close();
            unlink($temp);
        }

        public function testOdsWriterOutput(): void
        {
            $writer = new OdsWriter();
            $writer->stream = false;

            ob_start();
            $writer->output([['A', 'B'], ['1', '2']], 'test.ods');
            $output = ob_get_clean();

            $this->assertNotEmpty($output);

            $headers = $this->getMockHeaders();
            $this->assertTrue($this->hasHeaderPrefix(
                $headers,
                'Content-Type: application/vnd.oasis.opendocument.spreadsheet',
            ));
            $this->assertTrue(
                $this->hasHeaderPrefix($headers, 'Content-Length:'),
                'Buffered output should have Content-Length header',
            );
        }

        public function testOdsWriterOutputStream(): void
        {
            $writer = new OdsWriter();

            ob_start();
            $writer->output([['A', 'B'], ['1', '2']], 'test.ods');
            $output = ob_get_clean();

            $this->assertNotEmpty($output);

            $headers = $this->getMockHeaders();
            $this->assertTrue($this->hasHeaderPrefix(
                $headers,
                'Content-Type: application/vnd.oasis.opendocument.spreadsheet',
            ));
            $this->assertFalse(
                $this->hasHeaderPrefix($headers, 'Content-Length:'),
                'Streamed output cannot know its length; set $stream = false to buffer and send it',
            );

            $this->assertSame(
                20,
                unpack('v', substr($output, 4, 2))[1],
                'A streamed spreadsheet must stay on classic ZIP 2.0, never ZIP64',
            );
        }

        public function testAutoExtensions(): void
        {
            $data = [['A', 'B'], ['1', '2']];

            // CSV
            $writer = new CsvWriter();
            ob_start();
            $writer->output($data, 'test');
            ob_end_clean();
            $headers = $this->getMockHeaders();
            $this->assertTrue($this->hasHeaderPrefix($headers, 'Content-Disposition: attachment; filename="test.csv"'));
            $GLOBALS['baresheet_mock_headers'] = [];

            // XLSX
            $writer = new XlsxWriter();
            ob_start();
            $writer->output($data, 'test');
            ob_end_clean();
            $headers = $this->getMockHeaders();
            $this->assertTrue($this->hasHeaderPrefix(
                $headers,
                'Content-Disposition: attachment; filename="test.xlsx"',
            ));
            $GLOBALS['baresheet_mock_headers'] = [];

            // ODS
            $writer = new OdsWriter();
            ob_start();
            $writer->output($data, 'test');
            ob_end_clean();
            $headers = $this->getMockHeaders();
            $this->assertTrue($this->hasHeaderPrefix($headers, 'Content-Disposition: attachment; filename="test.ods"'));
            $GLOBALS['baresheet_mock_headers'] = [];

            // Verify file system
            $temp = sys_get_temp_dir() . '/bs_test_' . uniqid();
            $writer = new XlsxWriter();
            $writer->writeFile($data, $temp);
            $this->assertFileExists($temp);
            unlink($temp);
        }

        public function testWriteFileUsesExactPathInEveryWriter(): void
        {
            foreach ([new CsvWriter(), new XlsxWriter(), new OdsWriter()] as $writer) {
                $temp = sys_get_temp_dir() . '/bs_exact_' . uniqid();
                try {
                    $writer->writeFile([[1]], $temp);
                    $this->assertFileExists($temp);
                    foreach (['.csv', '.xlsx', '.ods'] as $extension) {
                        $this->assertFileDoesNotExist($temp . $extension);
                    }
                } finally {
                    if (is_file($temp)) {
                        unlink($temp);
                    }
                }
            }
        }

        public function testOutputHeaders(): void
        {
            Spread::outputHeaders('text/csv', 'test.csv', 100);
            $headers = $this->getMockHeaders();
            $this->assertTrue($this->hasHeaderPrefix($headers, 'Content-Type: text/csv'));
            $this->assertTrue($this->hasHeaderPrefix($headers, 'Content-Length: 100'));
        }

        public function testOutputHeadersWithoutSize(): void
        {
            Spread::outputHeaders('application/pdf', 'report.pdf');
            $headers = $this->getMockHeaders();
            $this->assertTrue($this->hasHeaderPrefix($headers, 'Content-Type: application/pdf'));
            $this->assertFalse($this->hasHeaderPrefix($headers, 'Content-Length:'));
        }

        public function testBaresheetOutputCsv(): void
        {
            ob_start();
            Baresheet::output([['A', 'B'], ['1', '2']], 'test.csv');
            $output = ob_get_clean();

            $this->assertNotEmpty($output);
            $headers = $this->getMockHeaders();
            $this->assertTrue($this->hasHeaderPrefix($headers, 'Content-Type: text/csv'));
        }

        public function testBaresheetOutputXlsx(): void
        {
            ob_start();
            Baresheet::output([['A', 'B'], ['1', '2']], 'test.xlsx');
            $output = ob_get_clean();

            $this->assertNotEmpty($output);
            $headers = $this->getMockHeaders();
            $this->assertTrue($this->hasHeaderPrefix(
                $headers,
                'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ));
        }
    }
}
