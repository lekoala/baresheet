<?php

declare(strict_types=1);

namespace LeKoala\Baresheet;

use Generator;
use LeKoala\Baresheet\Exception\UnsupportedFormatException;

/**
 * Lightweight helper for reading/writing without knowing the format upfront.
 *
 * Detects file type by file extension or content inspection and delegates
 * to the appropriate reader/writer. No adapter-routing machinery — just
 * concrete implementations.
 *
 * @phpstan-type WritableCell bool|float|int|string|\Stringable|null
 * @phpstan-type TemporalCell \DateTimeInterface|\Time\Duration
 * @phpstan-type FacadeWritableCell WritableCell|TemporalCell
 * @phpstan-type WritableRow array<int|string, FacadeWritableCell>
 *
 * The write methods accept the common denominator for all formats, plus the
 * temporal cells above, which apply to XLSX/ODS writes.
 */
class Baresheet
{
    private const EXT_CSV = 'csv';
    private const EXT_XLSX = 'xlsx';
    private const EXT_ODS = 'ods';

    /**
     * Read a file, auto-detecting format from extension. XLSX/ODS values are
     * canonical text unless Options::$stringifyValues is explicitly false.
     *
     * @return Generator<mixed>
     * @throws UnsupportedFormatException If the format can't be determined or isn't supported.
     */
    public static function read(string $filename, ?Options $options = null): Generator
    {
        Spread::isSafePath($filename);
        $ext = self::getExtension($filename);
        $reader = self::getReader($ext);
        self::applyFacadeReadOptions($reader, $options);
        return $reader->readFile($filename);
    }

    /**
     * Read from a raw string, detecting format from content bytes or explicit ext.
     * XLSX/ODS values are canonical text unless Options::$stringifyValues is explicitly false.
     *
     * @param string|null $ext  Force extension ('csv', 'xlsx', or 'ods'). Auto-detects if null.
     * @return Generator<mixed>
     * @throws UnsupportedFormatException If the format can't be determined or isn't supported.
     */
    public static function readString(string $contents, ?string $ext = null, ?Options $options = null): Generator
    {
        $ext ??= Spread::getExtensionForContent($contents);
        $reader = self::getReader($ext);
        self::applyFacadeReadOptions($reader, $options);
        return $reader->readString($contents);
    }

    /**
     * Write data to a file, format determined by extension.
     *
     * @param iterable<WritableRow> $data
     * @throws UnsupportedFormatException If the format can't be determined or isn't supported.
     */
    public static function write(iterable $data, string $filename, ?Options $options = null): bool
    {
        Spread::isSafePath($filename);
        $ext = self::getExtension($filename);
        $writer = self::getWriter($ext);
        $options?->applyTo($writer);
        return $writer->writeFile($data, $filename);
    }

    /**
     * Write data to a stream. Extension is required.
     *
     * @param iterable<WritableRow> $data
     * @param string $ext  'csv', 'xlsx', or 'ods'
     * @return resource The opened stream containing the data. It is the caller's responsibility to close it.
     */
    public static function writeStream(iterable $data, string $ext, ?Options $options = null)
    {
        $writer = self::getWriter($ext);
        $options?->applyTo($writer);
        return $writer->writeStream($data);
    }

    /**
     * Write data to a string. Extension is required.
     *
     * @param iterable<WritableRow> $data
     * @param string $ext  'csv', 'xlsx', or 'ods'
     */
    public static function writeString(iterable $data, string $ext, ?Options $options = null): string
    {
        $writer = self::getWriter($ext);
        $options?->applyTo($writer);
        return $writer->writeString($data);
    }

    /**
     * Stream data as a download, format determined by extension.
     *
     * @param iterable<WritableRow> $data
     * @throws UnsupportedFormatException If the format can't be determined or isn't supported.
     */
    public static function output(iterable $data, string $filename, ?Options $options = null): void
    {
        $ext = self::getExtension($filename);
        $writer = self::getWriter($ext);
        $options?->applyTo($writer);
        $writer->output($data, $filename);
    }

    /**
     * Get a reader instance for the given extension.
     *
     * @throws UnsupportedFormatException
     */
    public static function getReader(string $ext): ReaderInterface
    {
        return match (strtolower($ext)) {
            self::EXT_CSV => new CsvReader(),
            self::EXT_XLSX => new XlsxReader(),
            self::EXT_ODS => new OdsReader(),
            default => throw new UnsupportedFormatException("Unsupported format: {$ext}"),
        };
    }

    /**
     * Get a writer instance for the given extension.
     *
     * @return CsvWriter|XlsxWriter|OdsWriter
     * @throws UnsupportedFormatException
     */
    public static function getWriter(string $ext): WriterInterface
    {
        return match (strtolower($ext)) {
            self::EXT_CSV => new CsvWriter(),
            self::EXT_XLSX => new XlsxWriter(),
            self::EXT_ODS => new OdsWriter(),
            default => throw new UnsupportedFormatException("Unsupported format: {$ext}"),
        };
    }

    /**
     * Facade reads normalize spreadsheet cells to canonical text unless the
     * caller explicitly opts into native values. Concrete readers keep their
     * native-by-default contract.
     */
    private static function applyFacadeReadOptions(ReaderInterface $reader, ?Options $options): void
    {
        if (
            (
                $options === null
                || $options->stringifyValues === null
            )
            && (
                $reader instanceof XlsxReader
                || $reader instanceof OdsReader
            )
        ) {
            $reader->stringifyValues = true;
        }
        $options?->applyTo($reader);
    }

    protected static function getExtension(string $filename): string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (!$ext) {
            Spread::isSafePath($filename);
            if (is_file($filename)) {
                $header = @file_get_contents($filename, false, null, 0, 8192);
                if ($header !== false) {
                    return Spread::getExtensionForContent($header);
                }
                throw new UnsupportedFormatException(
                    'Cannot determine format: file has no extension and content could not be read',
                );
            }
            throw new UnsupportedFormatException(
                "Cannot determine format: file has no extension and does not exist at '{$filename}'",
            );
        }
        return $ext;
    }
}
