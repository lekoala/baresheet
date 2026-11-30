<?php

declare(strict_types=1);

namespace LeKoala\Baresheet\Internal;

use LeKoala\Baresheet\Exception\WriteException;
use LeKoala\Baresheet\HeaderSchema;

/**
 * Shared row preparation for the CSV/XLSX/ODS writers.
 *
 * @internal
 */
final class RowWrapper
{
    /**
     * Wrap data with header rows (flat or hierarchical) according to the schema.
     *
     * Without a schema, the first associative row defines the columns: its keys
     * become the header and every following associative row is aligned on them.
     *
     * @param iterable<array<int|string, mixed>> $data
     * @param string $context Context used in errors, for example "sheet 'Sheet1'".
     * @return iterable<array<int|string, mixed>>
     */
    public static function wrapRows(
        iterable $data,
        ?HeaderSchema $schema,
        string $context,
        bool $strict = false,
    ): iterable {
        if ($schema !== null) {
            yield from $schema->headerRows();
            $rowNumber = 0;
            foreach ($data as $row) {
                $rowNumber++;
                if ($strict) {
                    self::assertRowMatchesSchema($row, $schema, $rowNumber, $context);
                } else {
                    self::assertNoUnknownAssociativePaths($row, $schema, $rowNumber, $context);
                }
                yield $schema->flattenRow((array) $row);
            }
            return;
        }

        $firstSeen = false;
        $rowNumber = 0;
        $strictWidth = null;
        $columnKeys = null;
        $columnKeysMap = null;
        foreach ($data as $row) {
            $rowNumber++;
            $isList = array_is_list($row);
            if (!$firstSeen) {
                $firstSeen = true;
                if (!$isList) {
                    $columnKeys = array_keys($row);
                    $columnKeysMap = array_flip($columnKeys);
                    yield $columnKeys;
                }
            }

            if ($strict) {
                if ($columnKeys !== null && $isList) {
                    throw new WriteException(
                        "Row {$rowNumber} mixes positional and associative data ({$context})",
                    );
                }
                if ($columnKeys !== null) {
                    self::assertSameKeys($row, $columnKeys, $rowNumber, $context);
                } elseif (!$isList) {
                    throw new WriteException(
                        "Row {$rowNumber} mixes positional and associative data ({$context})",
                    );
                } elseif ($strictWidth === null) {
                    $strictWidth = count($row);
                } elseif (count($row) !== $strictWidth) {
                    throw new WriteException(
                        "Row {$rowNumber} has " . count($row) . " columns, expected {$strictWidth} ({$context})",
                    );
                }
            }

            if ($isList || $columnKeys === null) {
                // Positional rows are written as-is. Once the first row is a list no
                // header is invented mid-stream, so later associative rows keep their
                // array order too (matching positional semantics).
                yield $isList ? $row : array_values($row);
                continue;
            }

            if (array_keys($row) === $columnKeys) {
                yield array_values($row);
                continue;
            }

            // Unknown keys would be silently dropped by alignment, so they are
            // rejected instead of losing data.
            foreach ($row as $key => $_value) {
                if (!isset($columnKeysMap[$key])) {
                    throw new WriteException(
                        "Row contains column key '{$key}' absent from the header ({$context})",
                    );
                }
            }
            $aligned = [];
            foreach ($columnKeys as $key) {
                $aligned[] = $row[$key] ?? null;
            }
            yield $aligned;
        }
    }

    /**
     * Validate a row against an explicit schema before flattenRow() can pad or
     * truncate it. Positional rows must have the terminal column count;
     * associative rows must carry exactly the terminal paths, in any order.
     *
     * @param array<int|string, mixed> $row
     */
    private static function assertRowMatchesSchema(
        array $row,
        HeaderSchema $schema,
        int $rowNumber,
        string $context,
    ): void {
        $expectedCount = $schema->columnCount();
        if (array_is_list($row)) {
            $actualCount = count($row);
            if ($actualCount !== $expectedCount) {
                throw new WriteException(
                    "Row {$rowNumber} has {$actualCount} columns, expected {$expectedCount} ({$context})",
                );
            }
            return;
        }

        $expected = [];
        foreach ($schema->paths() as $path) {
            $expected[implode("\0", $path)] = $path;
        }
        $actual = [];
        self::collectAssociativePaths($row, [], $actual, $expected, self::schemaPathPrefixes($expected));

        $missing = array_diff_key($expected, $actual);
        $unknown = array_diff_key($actual, $expected);
        if ($missing !== [] || $unknown !== []) {
            $parts = [];
            if ($missing !== []) {
                $parts[] = 'missing columns: ' . implode(', ', array_map(self::formatPath(...), $missing));
            }
            if ($unknown !== []) {
                $parts[] = 'unknown columns: ' . implode(', ', array_map(self::formatPath(...), $unknown));
            }
            throw new WriteException(
                "Row {$rowNumber} does not match the strict header schema ({$context}): " . implode('; ', $parts),
            );
        }
    }

    /**
     * Reject associative data that flattenRow() would silently drop. Missing
     * columns remain permissive in non-strict mode.
     *
     * @param array<int|string, mixed> $row
     */
    private static function assertNoUnknownAssociativePaths(
        array $row,
        HeaderSchema $schema,
        int $rowNumber,
        string $context,
    ): void {
        if (array_is_list($row)) {
            return;
        }

        $expected = [];
        foreach ($schema->paths() as $path) {
            $expected[implode("\0", $path)] = $path;
        }
        $actual = [];
        self::collectAssociativePaths($row, [], $actual, $expected, self::schemaPathPrefixes($expected));
        $unknown = array_diff_key($actual, $expected);
        if ($unknown !== []) {
            throw new WriteException(
                "Row {$rowNumber} contains unknown columns ({$context}): "
                    . implode(', ', array_map(self::formatPath(...), $unknown)),
            );
        }
    }

    /**
     * @param array<int|string, mixed> $row
     * @param string[] $prefix
     * @param array<string, string[]> $paths
     * @param array<string, string[]> $expected
     * @param array<string, true> $expectedPrefixes
     */
    private static function collectAssociativePaths(
        array $row,
        array $prefix,
        array &$paths,
        array $expected,
        array $expectedPrefixes,
    ): void {
        foreach ($row as $key => $value) {
            $path = [...$prefix, (string) $key];
            $pathKey = implode("\0", $path);
            if (is_array($value)) {
                if ($value === []) {
                    if (!isset($expectedPrefixes[$pathKey])) {
                        $paths[$pathKey] = $path;
                    }
                    continue;
                }
                /** @var array<int|string, mixed> $value */
                self::collectAssociativePaths($value, $path, $paths, $expected, $expectedPrefixes);
                continue;
            }
            if ($value === null && isset($expectedPrefixes[$pathKey]) && !isset($expected[$pathKey])) {
                // A null group means all its declared children are absent; it is
                // not an unknown terminal column.
                continue;
            }
            $paths[$pathKey] = $path;
        }
    }

    /**
     * @param array<string, string[]> $paths
     * @return array<string, true>
     */
    private static function schemaPathPrefixes(array $paths): array
    {
        $prefixes = [];
        foreach ($paths as $path) {
            for ($length = 1, $max = count($path); $length < $max; $length++) {
                $prefixes[implode("\0", array_slice($path, 0, $length))] = true;
            }
        }
        return $prefixes;
    }

    /** @param string[] $path */
    private static function formatPath(array $path): string
    {
        return implode('.', $path);
    }

    /**
     * @param array<int|string, mixed> $row
     * @param array<int|string> $expectedKeys
     */
    private static function assertSameKeys(array $row, array $expectedKeys, int $rowNumber, string $context): void
    {
        $actualKeys = array_keys($row);
        $missing = array_diff($expectedKeys, $actualKeys);
        $unknown = array_diff($actualKeys, $expectedKeys);
        if ($missing === [] && $unknown === []) {
            return;
        }

        $parts = [];
        if ($missing !== []) {
            $parts[] = 'missing columns: ' . implode(', ', array_map('strval', $missing));
        }
        if ($unknown !== []) {
            $parts[] = 'unknown columns: ' . implode(', ', array_map('strval', $unknown));
        }
        throw new WriteException(
            "Row {$rowNumber} does not match the strict header schema ({$context}): " . implode('; ', $parts),
        );
    }
}
