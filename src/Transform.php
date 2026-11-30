<?php

declare(strict_types=1);

namespace LeKoala\Baresheet;

use DateTimeImmutable;
use Generator;
use LeKoala\Baresheet\Exception\InvalidRowException;

/**
 * Data transformation pipelines for spreadsheet rows.
 *
 * These are generator-based transformers that compose cleanly with
 * reader/writer pipelines. They add zero overhead when not used and
 * chain naturally with the PHP 8.5 pipe operator.
 *
 * All methods accept iterable<array> and yield arrays lazily.
 */
class Transform
{
    /**
     * Trim whitespace from string cell values.
     *
     * @param iterable<array<mixed>> $data
     * @return Generator<array<mixed>>
     */
    public static function trim(iterable $data, bool $trimKeys = false): Generator
    {
        foreach ($data as $row) {
            $trimmed = [];
            foreach ($row as $k => $v) {
                $v = is_string($v) ? trim($v) : $v;
                if ($trimKeys && is_string($k)) {
                    $k = trim($k);
                }
                $trimmed[$k] = $v;
            }
            yield $trimmed;
        }
    }

    /**
     * Replace null values with a string representation.
     *
     * @param iterable<array<mixed>> $data
     * @return Generator<array<mixed>>
     */
    public static function nullAs(iterable $data, string $value): Generator
    {
        foreach ($data as $row) {
            $replaced = [];
            foreach ($row as $k => $v) {
                $replaced[$k] = $v === null ? $value : $v;
            }
            yield $replaced;
        }
    }

    /**
     * Replace boolean values with string representations.
     *
     * @param iterable<array<mixed>> $data
     * @return Generator<array<mixed>>
     */
    public static function boolAs(iterable $data, string $true, string $false): Generator
    {
        foreach ($data as $row) {
            $replaced = [];
            foreach ($row as $k => $v) {
                if (is_bool($v)) {
                    $replaced[$k] = $v ? $true : $false;
                } else {
                    $replaced[$k] = $v;
                }
            }
            yield $replaced;
        }
    }

    /**
     * Apply a custom transformation to each cell.
     *
     * Callback receives (mixed $cell, int|string $column) and returns the new value.
     *
     * @param iterable<array<mixed>> $data
     * @param callable(mixed, int|string): mixed $fn
     * @return Generator<array<mixed>>
     */
    public static function map(iterable $data, callable $fn): Generator
    {
        foreach ($data as $row) {
            $mapped = [];
            foreach ($row as $k => $v) {
                $mapped[$k] = $fn($v, $k);
            }
            yield $mapped;
        }
    }

    /**
     * Apply a custom transformation to each row.
     *
     * Unlike {@see map()} which transforms individual cells, this maps entire rows.
     * Callback receives (array $row, int $index) and must return the new row.
     *
     * @param iterable<array<mixed>> $data
     * @param callable(array<mixed>, int): array<mixed> $fn
     * @return Generator<array<mixed>>
     */
    public static function mapRows(iterable $data, callable $fn): Generator
    {
        $index = 0;
        foreach ($data as $row) {
            yield $fn($row, $index);
            $index++;
        }
    }

    /**
     * Filter rows based on a predicate.
     *
     * Callback receives (array $row, int $index) and must return bool.
     * Only rows where the callback returns true are yielded.
     *
     * @template TRow of array
     * @param iterable<TRow> $data
     * @param callable(TRow, int): bool $fn
     * @return Generator<int, TRow>
     */
    public static function filter(iterable $data, callable $fn): Generator
    {
        $index = 0;
        foreach ($data as $row) {
            if ($fn($row, $index)) {
                yield $row;
            }
            $index++;
        }
    }

    /**
     * Cast columns to specific types.
     *
     * $types maps column names (assoc mode) or indices (non-assoc) to type strings:
     * 'int', 'float', 'bool', 'string', 'date'.
     *
     * For 'date', values are parsed as ISO 8601 strings and returned as
     * DateTimeImmutable. A DateTimeInterface value passes through as an
     * immutable instance (a mutable DateTime is converted to DateTimeImmutable).
     *
     * @param iterable<array<mixed>> $data
     * @param array<int|string, string> $types
     * @return Generator<array<mixed>>
     */
    public static function cast(iterable $data, array $types): Generator
    {
        foreach ($data as $row) {
            $casted = [];
            foreach ($row as $k => $v) {
                if (isset($types[$k])) {
                    $v = self::castValue($v, $types[$k]);
                }
                $casted[$k] = $v;
            }
            yield $casted;
        }
    }

    /**
     * Batch rows into chunks of a given size.
     *
     * Yields arrays of up to $size rows. The last chunk may be smaller.
     *
     * @template TRow
     * @param iterable<TRow> $data
     * @return Generator<int, list<TRow>>
     */
    public static function chunk(iterable $data, int $size): Generator
    {
        if ($size <= 0) {
            throw new \InvalidArgumentException('Chunk size must be a positive integer, got ' . $size);
        }

        $chunk = [];
        foreach ($data as $row) {
            $chunk[] = $row;
            if (count($chunk) >= $size) {
                yield $chunk;
                $chunk = [];
            }
        }
        if (!empty($chunk)) {
            yield $chunk;
        }
    }

    /**
     * Slice an iterable without materializing it.
     *
     * Results are reindexed from 0, regardless of the original iterable's keys.
     *
     * @template TRow
     * @param iterable<TRow> $data
     * @return Generator<int, TRow>
     */
    public static function slice(iterable $data, int $offset = 0, ?int $limit = null): Generator
    {
        if ($offset < 0) {
            throw new \InvalidArgumentException('Offset must be greater than or equal to 0.');
        }

        if ($limit !== null && $limit < 0) {
            throw new \InvalidArgumentException('Limit must be greater than or equal to 0.');
        }

        if ($limit === 0) {
            return;
        }

        $position = 0;
        $yielded = 0;

        foreach ($data as $item) {
            if ($position++ < $offset) {
                continue;
            }

            yield $item;

            if ($limit !== null && ++$yielded >= $limit) {
                return;
            }
        }
    }

    /**
     * Cast columns to specific types, throwing on invalid values.
     *
     * Same interface as cast(), but throws InvalidRowException with
     * the row number, column, value, and expected type when a value
     * cannot be cast. Integer, float, and date inputs must use strict
     * numeric or ISO lexemes rather than PHP's permissive parsing forms.
     *
     * @param iterable<array<mixed>> $data
     * @param array<int|string, string> $types
     * @return Generator<array<mixed>>
     * @throws InvalidRowException If a value can't be cast to its declared type.
     * @throws \InvalidArgumentException If a declared type is not recognized.
     */
    public static function castStrict(iterable $data, array $types): Generator
    {
        $rowNum = 0;
        foreach ($data as $row) {
            $casted = [];
            foreach ($row as $k => $v) {
                if (isset($types[$k])) {
                    $v = self::castValueStrict($v, $types[$k], $rowNum, $k);
                }
                $casted[$k] = $v;
            }
            yield $casted;
            $rowNum++;
        }
    }

    /**
     * Cast a single value to the requested type.
     *
     * Supports nullable prefixes: ?int, ?float, ?bool, ?string, ?date
     *
     * Non-nullable types always return their type, never null:
     *   '' or null → PHP default (0, 0.0, false, '')
     * Nullable types return null for '' or null input.
     * Date is always effectively nullable (can't construct from nothing).
     */
    private static function castValue(mixed $value, string $type): mixed
    {
        $isNullable = str_starts_with($type, '?');
        $baseType = $isNullable ? substr($type, 1) : $type;

        if ($value === null || $value === '') {
            if ($isNullable || $baseType === 'date') {
                return null;
            }

            return match ($baseType) {
                'string' => '',
                'int' => 0,
                'float' => 0.0,
                'bool' => false,
                default => $value,
            };
        }

        if ($baseType === 'date' && $value instanceof \DateTimeInterface) {
            return $value instanceof DateTimeImmutable
                ? $value
                : DateTimeImmutable::createFromInterface($value);
        }

        $str = is_scalar($value) || $value instanceof \Stringable
            ? (string) $value
            : '';

        return match ($baseType) {
            'int' => self::castInt($str, $isNullable),
            'float' => self::castFloat($str, $isNullable),
            'bool' => filter_var($str, FILTER_VALIDATE_BOOLEAN),
            'string' => $str,
            'date' => self::castDate($str),
            default => $value,
        };
    }

    /**
     * Cast a single value in strict mode, throwing on invalid input.
     */
    private static function castValueStrict(mixed $value, string $type, int $rowNum, int|string $col): mixed
    {
        $isNullable = str_starts_with($type, '?');
        $baseType = $isNullable ? substr($type, 1) : $type;

        if ($value === null || $value === '') {
            if ($isNullable || $baseType === 'date') {
                return null;
            }
            throw new InvalidRowException(
                "Row {$rowNum}: Column '{$col}' cannot be null/empty for type {$type}",
                row: $rowNum,
                column: (string) $col,
            );
        }

        if ($baseType === 'date' && $value instanceof \DateTimeInterface) {
            return $value instanceof DateTimeImmutable
                ? $value
                : DateTimeImmutable::createFromInterface($value);
        }

        if (!is_scalar($value) && !$value instanceof \Stringable) {
            throw new InvalidRowException(
                "Row {$rowNum}: Column '{$col}' cannot be cast to {$type}",
                row: $rowNum,
                column: (string) $col,
            );
        }

        return match ($baseType) {
            'int' => self::castIntStrict($value, $rowNum, $col),
            'float' => self::castFloatStrict($value, $rowNum, $col),
            'bool' => self::castBoolStrict($value, $rowNum, $col),
            'string' => (string) $value,
            'date' => self::castDateStrict((string) $value, $rowNum, $col),
            default => throw new \InvalidArgumentException(
                "Row {$rowNum}: Column '{$col}' has unknown type '{$type}'",
            ),
        };
    }

    private static function castIntStrict(mixed $value, int $rowNum, int|string $col): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && is_finite($value) && floor($value) === $value) {
            $int = (int) $value;
            if ((float) $int === $value) {
                return $int;
            }
        }
        if (is_string($value) || $value instanceof \Stringable) {
            $str = (string) $value;
            $int = self::parseStrictIntegerString($str);
            if ($int !== null) {
                return $int;
            }
        }
        $display = is_scalar($value) || $value instanceof \Stringable ? (string) $value : get_debug_type($value);
        throw new InvalidRowException(
            "Row {$rowNum}: Column '{$col}' value '{$display}' is not a valid integer",
            row: $rowNum,
            column: (string) $col,
        );
    }

    private static function parseStrictIntegerString(string $str): ?int
    {
        if (preg_match('/^[+-]?[0-9]+$/D', $str) !== 1) {
            return null;
        }

        $negative = str_starts_with($str, '-');
        $magnitude = ltrim($str, '+-');
        $magnitude = ltrim($magnitude, '0');
        if ($magnitude === '') {
            return 0;
        }

        $maxMagnitude = $negative ? substr((string) PHP_INT_MIN, 1) : (string) PHP_INT_MAX;
        $length = strlen($magnitude);
        if ($length > strlen($maxMagnitude)) {
            return null;
        }
        if ($length === strlen($maxMagnitude) && strcmp($magnitude, $maxMagnitude) > 0) {
            return null;
        }

        return (int) $str;
    }

    private static function castFloatStrict(mixed $value, int $rowNum, int|string $col): float
    {
        if (is_int($value)) {
            return (float) $value;
        }
        if (is_float($value) && is_finite($value)) {
            return $value;
        }
        if (is_string($value) || $value instanceof \Stringable) {
            $str = (string) $value;
            if (preg_match('/^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/D', $str) === 1) {
                $float = (float) $str;
                if (is_finite($float)) {
                    return $float;
                }
            }
        }
        $display = is_scalar($value) || $value instanceof \Stringable ? (string) $value : get_debug_type($value);
        throw new InvalidRowException(
            "Row {$rowNum}: Column '{$col}' value '{$display}' is not a valid float",
            row: $rowNum,
            column: (string) $col,
        );
    }

    private static function castBoolStrict(mixed $value, int $rowNum, int|string $col): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $str = is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
        $result = filter_var($str, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($result !== null) {
            return $result;
        }
        throw new InvalidRowException(
            "Row {$rowNum}: Column '{$col}' value '{$str}' is not a valid boolean",
            row: $rowNum,
            column: (string) $col,
        );
    }

    private static function castDateStrict(string $value, int $rowNum, int|string $col): DateTimeImmutable
    {
        $validShape =
            preg_match(
                '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2})?$/D',
                $value,
            ) === 1;
        if ($validShape && preg_match('/([+-])(\d{2}):(\d{2})$/D', $value, $offset) === 1) {
            $minutes = ((int) $offset[2] * 60) + (int) $offset[3];
            $validShape = $minutes <= (14 * 60);
        }

        try {
            $date = $validShape ? new DateTimeImmutable($value) : false;
        } catch (\Exception) {
            $date = false;
        }
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $date instanceof DateTimeImmutable
            && (
                $errors === false
                || (
                    $errors['warning_count'] === 0
                    && $errors['error_count'] === 0
                )
            )
        ) {
            return $date;
        }

        throw new InvalidRowException(
            "Row {$rowNum}: Column '{$col}' value '{$value}' is not a valid date",
            row: $rowNum,
            column: (string) $col,
        );
    }

    /**
     * Cast a string to int, respecting nullability.
     */
    private static function castInt(string $str, bool $isNullable): ?int
    {
        if (is_numeric($str)) {
            return (int) $str;
        }

        return $isNullable ? null : 0;
    }

    /**
     * Cast a string to float, respecting nullability.
     */
    private static function castFloat(string $str, bool $isNullable): ?float
    {
        if (is_numeric($str)) {
            return (float) $str;
        }

        return $isNullable ? null : 0.0;
    }

    /**
     * Cache for parsed dates to avoid object allocation overhead.
     * @var array<string, ?DateTimeImmutable>
     */
    private static array $dateCache = [];

    /**
     * Parse a string as a date.
     */
    private static function castDate(string $value): ?DateTimeImmutable
    {
        if (isset(self::$dateCache[$value])) {
            return clone self::$dateCache[$value];
        }

        if (array_key_exists($value, self::$dateCache)) {
            return null;
        }

        // Limit cache size to prevent memory leaks from millions of unique dates
        if (count(self::$dateCache) > 10_000) {
            self::$dateCache = [];
        }

        try {
            $date = new DateTimeImmutable($value);
            self::$dateCache[$value] = clone $date;
            return $date;
        } catch (\Exception) {
            self::$dateCache[$value] = null;
            return null;
        }
    }
}
