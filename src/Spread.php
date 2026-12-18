<?php

declare(strict_types=1);

namespace LeKoala\Baresheet;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use LeKoala\Baresheet\Exception\BaresheetException;
use LeKoala\Baresheet\Exception\InvalidDocumentException;
use LeKoala\Baresheet\Exception\WriteException;
use LeKoala\Baresheet\Internal\CsvSupport;
use LeKoala\Baresheet\Value\TimeValue;
use ZipArchive;

/**
 * Static utility methods shared by readers and writers.
 */
class Spread
{
    private const MAX_DATE_CACHE_SIZE = 10_000;

    // Proleptic-Gregorian day numbers (civilToDays) of fixed calendar anchors,
    // precomputed so the hot serial conversions never re-derive them per cell.
    private const DAYS_1899_12_30 = -25_569;
    private const DAYS_1899_12_31 = -25_568;
    private const DAYS_1904_01_01 = -24_107;
    private const DAYS_1582_10_15 = -141_427;

    /**
     * @return string
     * @internal
     */
    public static function getTempFilename(): string
    {
        $result = tempnam(sys_get_temp_dir(), 'BSH');
        if ($result === false) {
            throw new BaresheetException('Unable to create temp file');
        }
        return $result;
    }

    /**
     * @throws InvalidDocumentException
     * @internal
     */
    public static function isSafePath(string $path): void
    {
        CsvSupport::isSafePath($path);
    }

    /**
     * Determine format by inspecting raw bytes.
     * ZIP magic = check mimetype entry for ODS, otherwise XLSX. Non-ZIP = CSV.
     * Returns 'ods', 'xlsx', or 'csv'.
     */
    public static function getExtensionForContent(string $contents): string
    {
        // ZIP magic = PK \x03 \x04
        if (str_starts_with($contents, "\x50\x4B\x03\x04")) {
            // ZIP file — check for ODS mimetype marker
            if (str_contains($contents, 'application/vnd.oasis.opendocument.spreadsheet')) {
                return 'ods';
            }
            return 'xlsx';
        }
        return 'csv';
    }

    /**
     * Uses php://temp with a 4 MB memory cap before spilling to disk.
     *
     * @return resource
     * @internal
     */
    public static function getMaxMemTempStream()
    {
        return CsvSupport::getMaxMemTempStream();
    }

    /**
     * @return resource
     * @throws WriteException
     * @internal
     */
    public static function getOutputStream(string $filename = 'php://output')
    {
        return CsvSupport::getOutputStream($filename);
    }

    /**
     * @return resource
     * @throws InvalidDocumentException
     * @internal
     */
    public static function getInputStream(string $filename)
    {
        return CsvSupport::getInputStream($filename);
    }

    /** @internal */
    public static function ensureExtension(string $filename, string $ext): string
    {
        return CsvSupport::ensureExtension($filename, $ext);
    }

    /** @internal */
    public static function outputHeaders(string $contentType, string $filename, ?int $size = null): void
    {
        CsvSupport::outputHeaders($contentType, $filename, $size);
    }

    /**
     * Column letter to index. A = 1, AA = 27, etc.
     *
     * Accepts references of any length (columnLetter() can produce them); the
     * Excel grid limit (XFD = 16384) is enforced by the callers. Only integer
     * overflow is rejected here.
     *
     * @throws InvalidDocumentException On a malformed reference or one so large
     *                                  its value would overflow the int range.
     */
    public static function columnIndex(string $letter): int
    {
        /** @var array<string, int> $cache */
        static $cache = [];
        if (isset($cache[$letter])) {
            return $cache[$letter];
        }

        if (preg_match('/^[A-Za-z]+$/', $letter) !== 1) {
            throw new InvalidDocumentException("Invalid column reference '{$letter}'.");
        }

        $upper = strtoupper($letter);
        $length = strlen($upper);
        $maxReference = self::columnLetter(PHP_INT_MAX);
        $maxLength = strlen($maxReference);
        // References of equal length sort in the same order as their indexes.
        if ($length > $maxLength || ($length === $maxLength && strcmp($upper, $maxReference) > 0)) {
            throw new InvalidDocumentException('Column reference exceeds the integer range.');
        }

        $index = 0;
        for ($i = 0; $i < $length; $i++) {
            $digit = ord($upper[$i]) - 64;
            $index = ($index * 26) + $digit;
        }

        $cache[$letter] = $index;
        return $index;
    }

    /**
     * Resolve a 0-based column index from an int index or an Excel letter.
     *
     * Shared by per-column options (columnWidths, columnFormats) so Options
     * and writers validate keys identically: ints must be 0..16383, letters
     * must resolve to A..XFD.
     *
     * @param string $context Option name used in exception messages.
     * @internal
     */
    public static function columnIndex0(int|string $column, string $context = 'column'): int
    {
        if (is_int($column)) {
            if ($column < 0 || $column > 16_383) {
                throw new \InvalidArgumentException(
                    $context . ' keys must be 0-based column indexes (0..16383) or Excel letters (A..XFD), got '
                        . var_export($column, true),
                );
            }
            return $column;
        }
        if (preg_match('/^[A-Za-z]{1,3}$/', $column) !== 1) {
            throw new \InvalidArgumentException(
                $context . ' keys must be 0-based column indexes or Excel letters, got ' . var_export($column, true),
            );
        }
        $index = self::columnIndex(strtoupper($column));
        if ($index < 1 || $index > 16_384) {
            throw new \InvalidArgumentException(
                $context . ' column out of range (A..XFD), got ' . var_export($column, true),
            );
        }
        return $index - 1;
    }

    /**
     * Validate an Excel number format code from a per-column option.
     *
     * Takes mixed because it guards public mutable properties: callers can
     * assign a non-string at runtime even though the documented type is string.
     *
     * @param string $context Option name used in exception messages.
     * @internal
     */
    public static function validateNumberFormat(mixed $format, string $context = 'columnFormats'): string
    {
        if (!is_string($format) || $format === '' || strlen($format) > 255) {
            throw new \InvalidArgumentException(
                $context . ' values must be non-empty Excel number format codes (max 255 chars), got '
                    . var_export($format, true),
            );
        }
        return $format;
    }

    /**
     * Convert Excel serial date to a formatted string.
     *
     * Handles the 1900 date system including the Lotus 1-2-3 leap year bug.
     *
     * @link https://docs.sheetjs.com/docs/csf/features/dates/#1904-and-1900-date-systems
     */
    public static function excelDateToString(float|string $value, ?string $format = null, bool $is1904 = false): string
    {
        if (!is_numeric($value)) {
            return $value;
        }

        $floatValue = is_string($value) ? floatval($value) : $value;
        $value = (string) $value;

        if ($format === null) {
            if ($floatValue < 1 && $floatValue > 0) {
                $format = 'H:i:s';
            } else {
                $format = str_contains($value, '.') ? 'Y-m-d H:i:s' : 'Y-m-d';
            }
        }

        $cacheKey = $floatValue . '|' . $format . '|' . ($is1904 ? '1' : '0');

        /** @var array<string, string> */
        static $dateCache = [];

        if (isset($dateCache[$cacheKey])) {
            return $dateCache[$cacheKey];
        }

        /** @var array<string, \DateTime> */
        static $base1904 = [];
        /** @var array<string, \DateTime> */
        static $base1899_31 = [];
        /** @var array<string, \DateTime> */
        static $base1899_30 = [];
        /** @var array<string, int> */
        static $driftThresholds = [];

        $tz = date_default_timezone_get();

        if (!isset($base1904[$tz])) {
            $base1904[$tz] = new DateTime('1904-01-01');
            $base1899_31[$tz] = new DateTime('1899-12-31');
            $base1899_30[$tz] = new DateTime('1899-12-30');
            // Cache the strtotime result for the drift threshold in this timezone
            $driftThresholds[$tz] = (int) strtotime('1582-10-15');
        }

        if ($is1904) {
            $dt = clone $base1904[$tz];
        } else {
            // Excel day 60 = Feb 29 1900 (non-existent) — Lotus 1-2-3 bug compensation
            $dt = clone ($floatValue < 60 && $floatValue > 0 ? $base1899_31[$tz] : $base1899_30[$tz]);
        }

        $days = (int) floor($floatValue);
        $partDay = fmod($floatValue, 1);

        if ($days >= 0) {
            $days = '+' . $days;
        }
        $interval = "{$days} days";

        $dt->modify($interval);

        if ($partDay > 0) {
            $totalSeconds = (int) round($partDay * 86_400);
            $hours = intdiv($totalSeconds, 3600);
            $totalSeconds %= 3600;
            $minutes = intdiv($totalSeconds, 60);
            $seconds = $totalSeconds % 60;
            $dt->setTime($hours, $minutes, $seconds);
        }

        // Handle Julian to Gregorian calendar drift (approx 1 day every 128 years).
        // This adjustment is for historical dates before the Gregorian calendar transition (1582-10-15).
        // It treats Excel numbers as representing historical Julian dates.
        if ($dt->getTimestamp() < $driftThresholds[$tz]) {
            $year = (int) $dt->format('Y');
            // Cumulative drift formula: 10 days in 1582, increasing by 1 every century not divisible by 400.
            $drift = floor($year / 100) - floor($year / 400) - 2;
            if ($drift > 0) {
                $dt->modify("- {$drift} days");
            }
        }

        $result = $dt->format($format);

        if (count($dateCache) >= self::MAX_DATE_CACHE_SIZE) {
            $dateCache = [];
        }

        $dateCache[$cacheKey] = $result;

        return $result;
    }

    /**
     * Convert a DateTimeInterface to an Excel serial date number.
     *
     * The conversion reasons purely on the DateTimeInterface's own civil calendar
     * components (as displayed in its timezone), never on absolute time:
     * spreadsheet dates carry no timezone semantics, so no timezone
     * conversion is ever performed. The default PHP timezone is never read.
     *
     * The Excel quirks are preserved: the 1900/1904 date systems, the Lotus
     * 1-2-3 fake 1900-02-29 and the pre-Gregorian (Julian) day drift.
     */
    public static function dateToExcel(DateTimeInterface $dt, bool $is1904 = false): float
    {
        $year = (int) $dt->format('Y');
        $month = (int) $dt->format('n');
        $day = (int) $dt->format('j');
        $civilDays = self::civilToDays($year, $month, $day);

        if ($is1904) {
            $days = $civilDays - self::DAYS_1904_01_01;
        } else {
            $days = $civilDays - self::DAYS_1899_12_30;

            // Lotus 1-2-3 leap bug: 1900-01-01..1900-02-28 are shifted down by one
            // because Excel wrongly treats 1900 as a leap year (day 60).
            $ymd = $dt->format('Y-m-d');
            if ($ymd >= '1900-01-01' && $ymd <= '1900-02-28') {
                $days -= 1;
            }
        }

        // Inverse Julian-to-Gregorian correction for historical dates
        if ($civilDays < self::DAYS_1582_10_15) {
            $drift = (int) (floor($year / 100) - floor($year / 400) - 2);
            if ($drift > 0) {
                $days += $drift;
            }
        }

        $hour = (int) $dt->format('G');
        $minute = (int) $dt->format('i');
        $second = (int) $dt->format('s');
        $microsecond = (int) $dt->format('u');
        $timeFraction = (($hour * 3600) + ($minute * 60) + $second + ($microsecond / 1_000_000)) / 86_400;

        return $days + $timeFraction;
    }

    private static ?DateTimeZone $utc = null;

    /**
     * Shared neutral timezone for spreadsheet civil dates.
     */
    public static function utc(): DateTimeZone
    {
        return self::$utc ??= new DateTimeZone('UTC');
    }

    /**
     * Convert an Excel serial to a UTC DateTimeImmutable carrying the civil
     * spreadsheet components. Deterministic at microsecond precision and
     * independent of the default PHP timezone.
     */
    public static function excelDateToImmutable(float|string $value, bool $is1904 = false): DateTimeImmutable
    {
        $c = self::excelSerialToComponents($value, $is1904);

        return new DateTimeImmutable(sprintf(
            '%04d-%02d-%02d %02d:%02d:%02d.%06d',
            $c['year'],
            $c['month'],
            $c['day'],
            $c['hour'],
            $c['minute'],
            $c['second'],
            $c['microsecond'],
        ), self::utc());
    }

    /**
     * Strictly parse an ISO-8601 date/datetime (as stored in OOXML t="d"
     * cells) into a UTC-neutral DateTimeImmutable.
     *
     * Only a narrow set of ISO forms is accepted, with `T` or a space as the
     * date/time separator, and the string must be fully consumed: out-of-range
     * dates and trailing garbage are rejected rather than normalized. The result
     * keeps the source's civil components but carries no timezone — an embedded
     * offset is used for validation only.
     *
     * @return DateTimeImmutable|null Null when $value is not a valid ISO date.
     */
    public static function parseIsoDate(string $value): ?DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }

        // Narrow full-match shape: date[ T time][.fraction][offset]. The
        // offset is validated as a form only (Z or ±HH:MM); createFromFormat
        // below handles the calendar/range validation of the civil part.
        if (
            preg_match(
                '/^(\d{4}-\d{2}-\d{2})(?:[T ](\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?)?(Z|[+-]\d{2}:\d{2})?$/D',
                $value,
                $m,
                PREG_UNMATCHED_AS_NULL,
            ) !== 1
        ) {
            return null;
        }

        if ($m[4] !== null && $m[4] !== 'Z') {
            [$offsetHours, $offsetMinutes] = array_map('intval', explode(':', substr($m[4], 1)));
            // XML Schema timezone offsets range from -14:00 to +14:00, with
            // minutes forced to zero at the ±14 hour boundary.
            if ($offsetHours > 14 || $offsetMinutes > 59 || ($offsetHours === 14 && $offsetMinutes !== 0)) {
                return null;
            }
        }

        $core = $m[1];
        $format = '!Y-m-d';
        if ($m[2] !== null) {
            $core .= 'T' . $m[2];
            if ($m[3] !== null) {
                $core .= '.' . str_pad($m[3], 6, '0');
                $format = '!Y-m-d\TH:i:s.u';
            } else {
                $format = '!Y-m-d\TH:i:s';
            }
        }

        $date = DateTimeImmutable::createFromFormat($format, $core, self::utc());
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return new DateTimeImmutable($date->format('Y-m-d H:i:s.u'), self::utc());
    }

    /**
     * Canonical time-of-day string ("HH:MM:SS[.ffffff]").
     *
     * @internal
     */
    public static function formatTimeComponents(int $hour, int $minute, int $second, int $microsecond = 0): string
    {
        $result = sprintf('%02d:%02d:%02d', $hour, $minute, $second);
        if ($microsecond > 0) {
            $result .= '.' . str_pad((string) $microsecond, 6, '0', STR_PAD_LEFT);
        }
        return $result;
    }

    /**
     * Convert an Excel day fraction into a time of day.
     */
    public static function excelTimeToTimeValue(float|string $value): TimeValue
    {
        $clock = self::excelTimeToClock($value);
        return new TimeValue($clock['hour'], $clock['minute'], $clock['second'], $clock['microsecond']);
    }

    /**
     * Convert an Excel day fraction into a canonical time-of-day string.
     */
    public static function excelTimeToString(float|string $value): string
    {
        $clock = self::excelTimeToClock($value);
        return self::formatTimeComponents($clock['hour'], $clock['minute'], $clock['second'], $clock['microsecond']);
    }

    /**
     * Decompose an Excel day fraction into clock components (within a day).
     *
     * @return array{hour: int, minute: int, second: int, microsecond: int}
     */
    private static function excelTimeToClock(float|string $value): array
    {
        $fraction = is_string($value) ? (float) $value : $value;
        $fraction -= floor($fraction);
        $clock = self::clockFromSecondsFloat($fraction * 86_400);
        return [
            'hour' => $clock['hour'],
            'minute' => $clock['minute'],
            'second' => $clock['second'],
            'microsecond' => $clock['microsecond'],
        ];
    }

    /**
     * Convert a time of day into an Excel day fraction.
     */
    public static function timeToExcel(TimeValue $time): float
    {
        return (
            (($time->hour * 3600.0) + ($time->minute * 60) + $time->second + ($time->microsecond / 1_000_000)) / 86_400
        );
    }

    /**
     * Days since 1970-01-01 in the proleptic Gregorian calendar, using pure
     * integer arithmetic. No timezone, no extension, no Unix timestamp.
     *
     * Algorithm from Howard Hinnant's chrono civil calendar; intdiv()
     * truncates toward zero exactly like C++ integer division.
     */
    private static function civilToDays(int $year, int $month, int $day): int
    {
        $year -= $month <= 2 ? 1 : 0;
        $era = intdiv($year, 400);
        $yoe = $year - ($era * 400);
        $doy = intdiv((153 * ($month + ($month > 2 ? -3 : 9))) + 2, 5) + $day - 1;
        $doe = ($yoe * 365) + intdiv($yoe, 4) - intdiv($yoe, 100) + $doy;
        return ($era * 146_097) + $doe - 719_468;
    }

    /**
     * Inverse of {@see self::civilToDays()}.
     *
     * @return array{0: int, 1: int, 2: int} [year, month, day]
     */
    private static function daysToCivil(int $days): array
    {
        $z = $days + 719_468;
        $era = intdiv($z, 146_097);
        $doe = $z - ($era * 146_097);
        $yoe = intdiv($doe - intdiv($doe, 1_460) + intdiv($doe, 36_524) - intdiv($doe, 146_096), 365);
        $year = $yoe + ($era * 400);
        $doy = $doe - ((365 * $yoe) + intdiv($yoe, 4) - intdiv($yoe, 100));
        $monthIndex = intdiv((5 * $doy) + 2, 153);
        $day = $doy - intdiv((153 * $monthIndex) + 2, 5) + 1;
        $month = $monthIndex + ($monthIndex < 10 ? 3 : -9);
        return [$year + ($month <= 2 ? 1 : 0), $month, $day];
    }

    /**
     * @return array{year:int, month:int, day:int, hour:int, minute:int, second:int, microsecond:int}
     */
    private static function excelSerialToComponents(float|string $value, bool $is1904): array
    {
        $floatValue = is_string($value) ? (float) $value : $value;
        $days = (int) floor($floatValue);
        $fraction = $floatValue - $days;

        if ($is1904) {
            $epoch = self::DAYS_1904_01_01;
        } else {
            // Serial 0 = 1899-12-30. Serials 1-59 are anchored to 1899-12-31
            // because Excel skips the non-existent 1900-02-29 (Lotus bug);
            // serials 60+ fall back onto 1899-12-30, so day 60 collapses to
            // 1900-02-28 exactly like Excel displays it.
            $epoch = $days > 0 && $days < 60 ? self::DAYS_1899_12_31 : self::DAYS_1899_12_30;
        }
        $totalDays = $epoch + $days;

        // Pre-Gregorian correction: serials are treated as Julian dates before
        // the 1582-10-15 Gregorian transition, mirroring excelDateToString().
        if ($totalDays < self::DAYS_1582_10_15) {
            $year = self::daysToCivil($totalDays)[0];
            $drift = (int) (floor($year / 100) - floor($year / 400) - 2);
            if ($drift > 0) {
                $totalDays -= $drift;
            }
        }

        [$year, $month, $day] = self::daysToCivil($totalDays);

        if ($fraction === 0.0) {
            // Fast path: midnight date-only cells avoid the full clock math.
            $clock = ['hour' => 0, 'minute' => 0, 'second' => 0, 'microsecond' => 0];
        } else {
            $clock = self::clockFromSecondsFloat($fraction * 86_400);
            if ($clock['carryDay']) {
                $totalDays++;
                [$year, $month, $day] = self::daysToCivil($totalDays);
            }
        }

        return [
            'year' => $year,
            'month' => $month,
            'day' => $day,
            'hour' => $clock['hour'],
            'minute' => $clock['minute'],
            'second' => $clock['second'],
            'microsecond' => $clock['microsecond'],
        ];
    }

    /**
     * Convert a day fraction (seconds since midnight) into a clock time.
     *
     * The conversion works in two steps — whole seconds first (via floor),
     * then the microsecond remainder — because a direct fraction
     * * 86_400_000_000 amplifies the double error up to a full second.
     *
     * A fraction of exactly 86400 seconds (e.g. 86399.9999996 rounding to
     * a whole microsecond) carries into the next day: carryDay is set and the
     * clock wraps to 00:00:00. A fraction of 86399.6 (23:59:59.600000) does
     * NOT carry — it is a time within the day.
     *
     * @return array{hour:int, minute:int, second:int, microsecond:int, carryDay:bool}
     */
    private static function clockFromSecondsFloat(float $secondsFloat): array
    {
        $seconds = (int) floor($secondsFloat);
        $microsecond = (int) round(($secondsFloat - $seconds) * 1_000_000);
        if ($microsecond >= 1_000_000) {
            $seconds++;
            $microsecond = 0;
        }

        $carryDay = false;
        if ($seconds >= 86_400) {
            $seconds -= 86_400;
            $carryDay = true;
        }

        $hour = intdiv($seconds, 3_600);
        $seconds %= 3_600;
        $minute = intdiv($seconds, 60);
        $second = $seconds % 60;
        return [
            'hour' => $hour,
            'minute' => $minute,
            'second' => $second,
            'microsecond' => $microsecond,
            'carryDay' => $carryDay,
        ];
    }

    /**
     * Read properties from any supported file (xlsx, ods, csv).
     *
     * @return array{format:string, meta: array{creator?: string, title?: string, subject?: string, keywords?: string, description?: string, category?: string, language?: string}, sheets:string[]}
     */
    public static function getProperties(string $filename): array
    {
        self::isSafePath($filename);
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        $arr = [
            'format' => $ext,
            'meta' => [],
            'sheets' => [],
        ];

        if ($ext === 'xlsx') {
            $zip = new ZipArchive();
            $result = $zip->open($filename);
            if ($result !== true) {
                throw new InvalidDocumentException(
                    'Failed to open zip archive, code: ' . self::zipError((int) $result),
                );
            }

            $props = self::zipGetData($zip, 'docProps/core.xml');
            if ($props) {
                $xml = self::safeXml($props);
                $xml->registerXPathNamespace('dc', 'http://purl.org/dc/elements/1.1/');
                $xml->registerXPathNamespace(
                    'cp',
                    'http://schemas.openxmlformats.org/package/2006/metadata/core-properties',
                );

                $xpathMap = [
                    'title' => '//dc:title',
                    'subject' => '//dc:subject',
                    'creator' => '//dc:creator',
                    'keywords' => '//cp:keywords',
                    'description' => '//dc:description',
                    'category' => '//cp:category',
                    'language' => '//dc:language',
                ];
                $arr['meta'] = self::extractMeta($xml, $xpathMap);
            }

            $arr['sheets'] = self::getXlsxSheetNames($zip);
            $zip->close();
        } elseif ($ext === 'ods') {
            $zip = new ZipArchive();
            $result = $zip->open($filename);
            if ($result !== true) {
                throw new InvalidDocumentException(
                    'Failed to open zip archive, code: ' . self::zipError((int) $result),
                );
            }

            $meta = self::zipGetData($zip, 'meta.xml');
            if ($meta) {
                $xml = self::safeXml($meta);
                $xml->registerXPathNamespace('dc', 'http://purl.org/dc/elements/1.1/');
                $xml->registerXPathNamespace('meta', 'urn:oasis:names:tc:opendocument:xmlns:meta:1.0');

                $xpathMap = [
                    'title' => '//dc:title',
                    'subject' => '//dc:subject',
                    'creator' => '//dc:creator',
                    'keywords' => '//meta:keyword',
                    'description' => '//dc:description',
                    'language' => '//dc:language',
                ];
                $arr['meta'] = self::extractMeta($xml, $xpathMap);
            }

            $arr['sheets'] = self::getOdsSheetNames($zip);
            $zip->close();
        }
        // CSV has no embedded metadata; return defaults

        /** @var array{format:lowercase-string, meta: array{creator?: string, title?: string, subject?: string, keywords?: string, description?: string, category?: string, language?: string}, sheets:array<string>} $arr */
        return $arr;
    }

    /**
     * Extract metadata from an XML document based on a mapping of keys to XPaths.
     *
     * @param \SimpleXMLElement $xml
     * @param array<string, string> $xpathMap Map of metadata key to XPath expression
     * @return array<string, string>
     */
    private static function extractMeta(\SimpleXMLElement $xml, array $xpathMap): array
    {
        $meta = [];
        foreach ($xpathMap as $key => $xpath) {
            $result = $xml->xpath($xpath);
            if ($result) {
                if ($key === 'keywords') {
                    $keywordStrings = array_map(static fn($k) => (string) $k, $result);
                    $meta[$key] = implode(', ', $keywordStrings);
                } else {
                    $meta[$key] = (string) $result[0];
                }
            }
        }
        return $meta;
    }

    /**
     * List sheet names from an XLSX or ODS file.
     *
     * @return string[]
     */
    public static function getSheetNames(string $filename): array
    {
        self::isSafePath($filename);
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        $zip = new ZipArchive();
        $result = $zip->open($filename);
        if ($result !== true) {
            throw new InvalidDocumentException('Failed to open zip archive, code: ' . self::zipError((int) $result));
        }
        $names = match ($ext) {
            'xlsx' => self::getXlsxSheetNames($zip),
            'ods' => self::getOdsSheetNames($zip),
            default => [],
        };
        $zip->close();

        return $names;
    }

    /**
     * @return string[]
     */
    private static function getXlsxSheetNames(ZipArchive $zip): array
    {
        $wbData = self::zipGetData($zip, 'xl/workbook.xml');
        if (!$wbData) {
            return [];
        }

        $xml = self::safeXml($wbData);
        $names = [];
        foreach ($xml->sheets->sheet as $sheet) {
            $names[] = (string) $sheet->attributes()->name;
        }
        return $names;
    }

    /**
     * @return string[]
     */
    private static function getOdsSheetNames(ZipArchive $zip): array
    {
        $contentData = self::zipGetData($zip, 'content.xml');
        if (!$contentData) {
            return [];
        }

        $xml = self::safeXml($contentData);
        $nsTable = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
        $nsOffice = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';
        $xml->registerXPathNamespace('table', $nsTable);
        $xml->registerXPathNamespace('office', $nsOffice);

        $tables = $xml->xpath('//office:body/office:spreadsheet/table:table');
        if (!$tables) {
            return [];
        }

        $names = [];
        foreach ($tables as $table) {
            $names[] = (string) $table->attributes($nsTable)->name;
        }
        return $names;
    }

    /**
     * Column index to letter. 1 = A, 27 = AA, etc.
     */
    public static function columnLetter(int $index): string
    {
        /** @var array<int, string> $cache */
        static $cache = [];
        if (isset($cache[$index])) {
            return $cache[$index];
        }

        $n = $index - 1;
        for ($r = ''; $n >= 0; $n = intdiv($n, 26) - 1) {
            $r = chr(($n % 26) + 0x41) . $r;
        }

        $cache[$index] = $r;
        return $r;
    }

    // -- Zip helpers --

    /** @internal */
    public static function zipOpenString(string $contents): ?ZipArchive
    {
        // openString('') creates a new archive, but an empty input is invalid for reading.
        if ($contents === '') {
            throw new InvalidDocumentException('Failed to open zip archive: empty input');
        }

        // Resolve the optional ext-zip method on PHP versions where it is available.
        $archiveType = new \ReflectionClass(ZipArchive::class);
        if (!$archiveType->hasMethod('openString')) {
            return null;
        }

        $zip = new ZipArchive();
        $result = $archiveType->getMethod('openString')->invoke($zip, $contents, ZipArchive::RDONLY);
        if ($result !== true) {
            $detail = is_int($result) ? ', code: ' . self::zipError($result) : '';
            throw new InvalidDocumentException('Failed to open zip archive' . $detail);
        }

        return $zip;
    }

    /** @internal */
    public static function zipError(int $code): string
    {
        return match ($code) {
            ZipArchive::ER_EXISTS => 'File already exists.',
            ZipArchive::ER_INCONS => 'Zip archive inconsistent.',
            ZipArchive::ER_INVAL => 'Invalid argument.',
            ZipArchive::ER_MEMORY => 'Malloc failure.',
            ZipArchive::ER_NOENT => 'No such file.',
            ZipArchive::ER_NOZIP => 'Not a zip archive.',
            ZipArchive::ER_OPEN => 'Can\'t open file.',
            ZipArchive::ER_READ => 'Read error.',
            ZipArchive::ER_SEEK => 'Seek error.',
            default => 'Unknown error code ' . $code . '.',
        };
    }

    /** @internal */
    public static function zipGetData(ZipArchive $zip, string $name, int $maxSize = 50_000_000): ?string
    {
        if ($zip->locateName($name) === false) {
            return null;
        }
        // Bounded stream read: the cap applies to actual decompressed bytes,
        // not the declared entry size.
        $stream = $zip->getStream($name);
        if ($stream === false) {
            return null;
        }
        $result = '';
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 65_536);
                if ($chunk === false) {
                    throw new InvalidDocumentException("Failed to read ZIP entry '{$name}'");
                }
                $result .= $chunk;
                if (strlen($result) > $maxSize) {
                    throw new InvalidDocumentException(
                        "ZIP entry '{$name}' exceeds maximum allowed size ({$maxSize} bytes).",
                    );
                }
            }
        } finally {
            fclose($stream);
        }
        return $result;
    }

    /**
     * Stage a ZIP entry to a temp file, enforcing the cap on actual
     * decompressed bytes rather than the falsifiable declared size.
     *
     * Carries both guarantees: fast rejection on declared metadata, then a
     * bounded copy that counts real bytes (one extra byte detects overflow).
     *
     * @param ?int $maxSize Null = unlimited.
     * @return string Temp filename, handed over only on success. Caller must unlink it.
     * @throws InvalidDocumentException
     * @internal
     */
    public static function zipStageEntry(ZipArchive $zip, string $name, ?int $maxSize): string
    {
        $stat = $zip->statName($name);
        if ($maxSize !== null && $stat !== false && $stat['size'] > $maxSize) {
            throw new InvalidDocumentException("ZIP entry '{$name}' exceeds maximum allowed size ({$maxSize} bytes).");
        }
        $stream = $zip->getStream($name);
        if ($stream === false) {
            throw new InvalidDocumentException("Failed to open ZIP entry '{$name}'");
        }
        $temp = null;
        $out = false;
        $staged = false;
        try {
            $temp = self::getTempFilename();
            $out = @fopen($temp, 'wb');
            if ($out === false) {
                throw new InvalidDocumentException("Failed to stage ZIP entry '{$name}'");
            }
            $copied = stream_copy_to_stream($stream, $out, $maxSize === null ? null : $maxSize + 1);
            if ($copied === false) {
                throw new InvalidDocumentException("Failed to stage ZIP entry '{$name}'");
            }
            if ($maxSize !== null && $copied > $maxSize) {
                throw new InvalidDocumentException(
                    "ZIP entry '{$name}' exceeds maximum allowed size ({$maxSize} bytes).",
                );
            }
            $staged = true;
            return $temp;
        } finally {
            fclose($stream);
            if (is_resource($out)) {
                fclose($out);
            }
            if (!$staged && $temp !== null && is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    /**
     * Parse XML string into SimpleXMLElement with LIBXML_NONET to prevent
     * external entity resolution (XXE/SSRF mitigation).
     *
     * @throws InvalidDocumentException If the XML can't be parsed.
     * @internal
     */
    public static function safeXml(string $data): \SimpleXMLElement
    {
        // Route libxml warnings through the internal error queue instead of the standard
        // error handler; SimpleXMLElement still throws on failure either way.
        $previous = libxml_use_internal_errors(true);
        try {
            return new \SimpleXMLElement($data, LIBXML_NONET);
        } catch (\Throwable $e) {
            throw new InvalidDocumentException('Invalid XML document', previous: $e);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Throw InvalidDocumentException when libxml captured errors while streaming.
     *
     * XMLReader::read()/next()/readString() return false on both clean EOF and
     * parse errors; without this check a truncated or corrupt worksheet is
     * indistinguishable from a complete one and yields silent partial data.
     * Always drains the queue, even when there is nothing to report.
     *
     * @throws InvalidDocumentException When libxml queued at least one error.
     * @internal
     */
    public static function throwOnXmlErrors(string $context): void
    {
        $errors = libxml_get_errors();
        libxml_clear_errors();
        if ($errors === []) {
            return;
        }
        $detail = trim((string) ($errors[0]->message ?? ''));
        throw new InvalidDocumentException(
            $detail !== '' ? "{$context}: {$detail}" : $context,
        );
    }

    /**
     * Build a cell address like "A1" or "$A$1".
     */
    public static function cellAddress(int $row = 0, int $column = 0, bool $absolute = false): string
    {
        $r = self::columnLetter($column + 1);
        if ($absolute) {
            return '$' . $r . '$' . ($row + 1);
        }
        return $r . ($row + 1);
    }

    /**
     * Strip invalid XML control characters (\x00-\x1F except tab, LF, CR).
     */
    private static function stripControlChars(string $str): string
    {
        if (
            strpbrk(
                $str,
                "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0B\x0C\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F",
            ) !== false
        ) {
            return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $str) ?? $str;
        }
        return $str;
    }

    /**
     * Reject strings that cannot be encoded as XML 1.0: invalid UTF-8 and the
     * XML-forbidden code points U+FFFE/U+FFFF. Control chars are deliberately
     * not rejected here; callers strip them via stripControlChars.
     *
     * @param string $context Human-readable location (cell or metadata field) for the error message.
     * @throws WriteException
     */
    private static function assertXmlSafeString(string $str, string $context): void
    {
        if (preg_match('//u', $str) !== 1) {
            throw new WriteException("Invalid UTF-8 in {$context}");
        }
        if (preg_match('/[\x{FFFE}\x{FFFF}]/u', $str) === 1) {
            throw new WriteException("Forbidden XML character (U+FFFE or U+FFFF) in {$context}");
        }
    }

    /**
     * Escape string for XML, stripping control chars (\x00-\x1F) except tab, LF, CR.
     *
     * The context may be a lazy callback so hot writers do not build a cell
     * address for every cell when the error message is never needed.
     *
     * @param string|\Closure():string $context Location (cell or metadata field) reported
     *                                          when the string cannot be encoded as valid XML 1.0.
     * @throws WriteException If $str is not valid UTF-8 or contains U+FFFE/U+FFFF.
     * @internal
     */
    public static function escapeXml(string $str, string|\Closure $context = 'value'): string
    {
        if ($str === '') {
            return '';
        }
        // Fast path for common plain-text strings: return early if no XML
        // special chars, invalid control chars or non-ASCII bytes exist.
        // Single-quoted so PCRE sees the \xNN sequences: PHP pre-parses \x in
        // double-quoted strings into raw bytes, whose NULs are only supported
        // in regex patterns since PHP 8.2.7.
        if (preg_match('/[&<>"\'\x00-\x08\x0B\x0C\x0E-\x1F\x80-\xFF]/', $str) !== 1) {
            return $str;
        }
        if ($context instanceof \Closure) {
            $context = $context();
        }
        self::assertXmlSafeString($str, $context);
        $str = self::stripControlChars($str);
        return htmlspecialchars($str, ENT_XML1 | ENT_COMPAT, 'UTF-8');
    }

    /**
     * Escape string for XML attributes (includes quotes)
     *
     * @param string|\Closure():string $context Location reported when the string is invalid XML 1.0.
     * @throws WriteException If $str is not valid UTF-8 or contains U+FFFE/U+FFFF.
     * @internal
     */
    public static function escapeXmlAttr(string $str, string|\Closure $context = 'value'): string
    {
        if ($str === '') {
            return '';
        }
        // Fast path for common plain-text strings: return early if no XML
        // special chars, invalid control chars or non-ASCII bytes exist.
        if (preg_match('/[&<>"\'\x00-\x08\x0B\x0C\x0E-\x1F\x80-\xFF]/', $str) !== 1) {
            return $str;
        }
        if ($context instanceof \Closure) {
            $context = $context();
        }
        self::assertXmlSafeString($str, $context);
        $str = self::stripControlChars($str);
        return str_replace(['&', '<', '>', '"', "'"], ['&amp;', '&lt;', '&gt;', '&quot;', '&apos;'], $str);
    }

    /**
     * Validate a sheet name against Excel restrictions.
     *
     * @throws InvalidArgumentException
     */
    public static function validateSheetName(string $name): string
    {
        if ($name === '') {
            throw new InvalidArgumentException('Sheet name must not be empty');
        }
        if (mb_strlen($name) > 31) {
            throw new InvalidArgumentException("Invalid XLSX sheet name: {$name}");
        }
        if (preg_match('~[\\\\/*?:\[\]]~u', $name)) {
            throw new InvalidArgumentException("Invalid XLSX sheet name: {$name}");
        }
        if (str_starts_with($name, "'")) {
            throw new InvalidArgumentException("Invalid XLSX sheet name: {$name}");
        }
        if (str_ends_with($name, "'")) {
            throw new InvalidArgumentException("Invalid XLSX sheet name: {$name}");
        }
        if (strcasecmp($name, 'History') === 0) {
            throw new InvalidArgumentException("Invalid XLSX sheet name: {$name}");
        }

        return $name;
    }

    /**
     * Reject a cell value outside the XLSX/ODS writer contract (arrays, resources, plain objects).
     *
     * @phpstan-assert scalar|\Stringable|DateTimeInterface|\Time\Duration|null $value
     * @throws WriteException
     * @internal
     */
    public static function assertWritableCell(mixed $value, string $format, string $context): void
    {
        if (
            $value === null
            || is_scalar($value)
            || $value instanceof \Stringable
            || $value instanceof DateTimeInterface
            || $value instanceof \Time\Duration
        ) {
            return;
        }
        throw new WriteException("Unsupported {$format} cell type: " . get_debug_type($value) . " in {$context}");
    }

    /**
     * Decide whether a value should be written as a numeric cell.
     *
     * Native int/float values are always numeric. Strings are classified as numeric
     * only when they are a canonical decimal — no sign (except a leading minus), no
     * leading zeros, no exponent — and have at most 15 significant digits. Excel only
     * guarantees 15 significant digits, so longer digit strings (IDs, EAN codes,
     * administrative or card numbers) must stay text to avoid silent truncation.
     * @internal
     */
    public static function isNumericCellValue(mixed $value): bool
    {
        if (is_int($value) || is_float($value)) {
            return true;
        }
        if ($value instanceof \Stringable) {
            $value = $value->__toString();
        }
        if (!is_string($value)) {
            return false;
        }

        if (preg_match('/^-?(0|[1-9][0-9]*)(\.[0-9]+)?\z/', $value) !== 1) {
            return false;
        }

        // Count significant digits only: strip the sign and the decimal point, then
        // drop the non-significant leading zeros ("0.0000012300" → "12300"). Trailing
        // zeros are part of the encoded precision and stay counted.
        $digits = str_replace(['-', '.'], '', $value);
        $significantDigits = ltrim($digits, '0');

        return strlen($significantDigits) <= 15;
    }

    /**
     * Deterministically parse a spreadsheet numeric cell into int|float.
     *
     * Excel only knows "number", not integer vs decimal, so this is the chosen
     * PHP representation, not a recovered semantic: an integer lexical value
     * (no sign, no leading zeros, no exponent) inside the PHP_INT range maps to
     * int; everything else maps to float.
     * @internal
     */
    public static function parseNumericValue(string $value): int|float
    {
        if (preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $value) === 1) {
            $maxMagnitude = (string) PHP_INT_MAX;
            $negative = str_starts_with($value, '-');
            $magnitude = $negative ? substr($value, 1) : $value;
            $magnitudeLength = strlen($magnitude);
            if ($magnitudeLength < strlen($maxMagnitude)) {
                return (int) $value;
            }
            if ($magnitudeLength === strlen($maxMagnitude)) {
                if (!$negative && $magnitude <= $maxMagnitude) {
                    return (int) $value;
                }
                if ($negative && $magnitude <= substr((string) PHP_INT_MIN, 1)) {
                    return (int) $value;
                }
            }
        }
        return (float) $value;
    }

    /**
     * Serialize a finite float for a raw XML numeric cell value.
     *
     * The result carries 17 significant digits (enough to round-trip the IEEE
     * double), is independent of the `precision` ini setting, and always uses
     * '.' as the decimal separator regardless of the active LC_NUMERIC locale.
     * Trailing fractional zeros are trimmed, so whole values are written as
     * plain integers ("5.0" -> "5"). Scientific notation is emitted for very
     * large or very small magnitudes (e.g. "1.0E+20").
     *
     * Notes on the downstream limits: Excel only stores/rounds to 15
     * significant digits, which is fine for floats (already doubles). PHP
     * integers above 2^53 cannot be represented exactly as XML numbers
     * because Excel parses them as IEEE doubles; keep long identifiers as
     * strings, an exact round-trip of large numeric ints is not guaranteed.
     *
     * @param float $value A finite value; callers reject NaN/INF first.
     * @internal
     */
    public static function serializeFloat(float $value): string
    {
        return CsvSupport::serializeFloat($value);
    }

    /**
     * Classify an Excel number format code into a semantic temporal type.
     *
     * This is an extension of what Baresheet already recognizes, not a full
     * Excel format parser. It deliberately checks for the literal elapsed
     * markers ([h], [mm], [s]) before stripping buckets, so colours/conditions/
     * locales ([Red], [>=100], [$-409]) never trigger a duration classification.
     *
     * @return 'number'|'date'|'datetime'|'time'|'duration'
     * @internal
     */
    public static function classifyNumberFormat(string $excelFormatCode): string
    {
        $lowerCode = strtolower($excelFormatCode);
        if ($lowerCode === 'general') {
            return 'number';
        }

        // Elapsed (duration) markers — only these brackets denote a duration.
        if (preg_match('/\[(?:h+|m+|s+)\]/', $lowerCode) === 1) {
            return 'duration';
        }

        // Strip colour/condition/locale buckets and quoted literals ("year",
        // "hour"), and drop escaped characters (\h displays a literal "h") so
        // they can't trigger false positives.
        $clean = (string) preg_replace('/\[[^\]]*\]/', '', $lowerCode);
        $clean = (string) preg_replace('/"[^"]*"/', '', $clean);
        $clean = (string) preg_replace('/\\\\./', '', $clean);

        // Week-of-year format code.
        if ($clean === 'ww') {
            return 'date';
        }

        // Conservative marker detection, mirroring the legacy behavior: a
        // letter is only a real marker as a double or inside a separator
        // pattern, so isolated literal letters never classify as temporal.
        $hasDate = (bool) preg_match('/yy|dd|mmm|d\/m|m\/d/', $clean);
        $hasTime = (bool) preg_match('/hh|ss|h:m|m:s|am\/pm|a\/p/', $clean);

        if ($hasDate) {
            return $hasTime ? 'datetime' : 'date';
        }
        return $hasTime ? 'time' : 'number';
    }

    /**
     * Whether a number format code renders as a date/time/duration cell.
     */
    public static function isDateTimeFormatCode(string $excelFormatCode): bool
    {
        return self::classifyNumberFormat($excelFormatCode) !== 'number';
    }

    /**
     * Canonical CSV text for a native spreadsheet value.
     */
    public static function stringifyValue(mixed $value): string
    {
        if ($value instanceof TimeValue) {
            return (string) $value;
        }
        if ($value instanceof \Time\Duration) {
            return self::stringifyDuration($value);
        }
        if ($value instanceof DateTimeInterface) {
            $time =
                (int) $value->format('H')
                + (int) $value->format('i')
                + (int) $value->format('s')
                + (int) $value->format('u');
            if ($time === 0) {
                return $value->format('Y-m-d');
            }
            return $value->format('Y-m-d H:i:s');
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_float($value)) {
            return self::serializeFloat($value);
        }
        if (is_scalar($value) || $value instanceof \Stringable) {
            return (string) $value;
        }
        return '';
    }

    /**
     * Canonical duration string: total hours may exceed 24, negative allowed.
     */
    public static function stringifyDuration(\Time\Duration $duration): string
    {
        $c = self::durationComponents($duration);
        return self::formatDurationComponents(
            $c['negative'],
            $c['hours'],
            $c['minutes'],
            $c['seconds'],
            $c['microsecond'],
        );
    }

    /**
     * Canonical duration string ("[-]H:MM:SS[.ffffff]").
     *
     * @internal
     */
    public static function formatDurationComponents(
        bool $negative,
        int $hours,
        int $minutes,
        int $seconds,
        int $microsecond = 0,
    ): string {
        // A zero duration is never negative.
        if ($negative && $hours === 0 && $minutes === 0 && $seconds === 0 && $microsecond === 0) {
            $negative = false;
        }
        $result = sprintf('%s%d:%02d:%02d', $negative ? '-' : '', $hours, $minutes, $seconds);
        if ($microsecond > 0) {
            $result .= '.' . str_pad((string) $microsecond, 6, '0', STR_PAD_LEFT);
        }
        return $result;
    }

    /**
     * Convert a duration to an Excel serial (days).
     */
    public static function durationToSerial(\Time\Duration $duration): float
    {
        $c = self::durationComponents($duration);
        return self::durationComponentsToSerial(
            $c['negative'],
            $c['hours'],
            $c['minutes'],
            $c['seconds'],
            $c['microsecond'],
        );
    }

    /**
     * Convert a duration in components to an Excel serial (days).
     *
     * @internal
     */
    public static function durationComponentsToSerial(
        bool $negative,
        int $hours,
        int $minutes,
        int $seconds,
        int $microsecond = 0,
    ): float {
        $totalSeconds = ($hours * 3600.0) + ($minutes * 60) + $seconds + ($microsecond / 1_000_000);
        $serial = $totalSeconds / 86_400;
        return $negative ? -$serial : $serial;
    }

    /**
     * Convert an Excel serial (days) to the canonical duration string.
     *
     * Component/float based so it never needs a 64-bit microsecond total.
     *
     * @throws InvalidArgumentException On non-finite serials.
     */
    public static function durationSerialToString(float $serial): string
    {
        if (!is_finite($serial)) {
            throw new InvalidArgumentException('Invalid duration serial: ' . var_export($serial, true));
        }

        $negative = $serial < 0;
        $secondsFloat = abs($serial) * 86_400.0;
        $hours = (int) floor($secondsFloat / 3600);
        $secondsFloat -= $hours * 3600;
        $minutes = (int) floor($secondsFloat / 60);
        $secondsFloat -= $minutes * 60;
        $seconds = (int) floor($secondsFloat);
        $microsecond = (int) round(($secondsFloat - $seconds) * 1_000_000);
        if ($microsecond >= 1_000_000) {
            $microsecond = 0;
            $seconds++;
            if ($seconds >= 60) {
                $seconds = 0;
                $minutes++;
                if ($minutes >= 60) {
                    $minutes = 0;
                    $hours++;
                }
            }
        }

        return self::formatDurationComponents($negative, $hours, $minutes, $seconds, $microsecond);
    }

    /**
     * Decompose a Time\Duration into its components.
     *
     * Sub-microsecond precision is truncated toward zero (not rounded), so a
     * duration of 999 nanoseconds maps to 0 microseconds.
     *
     * @return array{negative: bool, hours: int, minutes: int, seconds: int, microsecond: int}
     */
    private static function durationComponents(\Time\Duration $duration): array
    {
        $seconds = $duration->seconds;
        $hours = intdiv($seconds, 3_600);
        $seconds %= 3_600;
        $minutes = intdiv($seconds, 60);
        $seconds %= 60;
        return [
            'negative' => $duration->negative,
            'hours' => $hours,
            'minutes' => $minutes,
            'seconds' => $seconds,
            'microsecond' => intdiv($duration->nanoseconds, 1_000),
        ];
    }

    /**
     * ISO-8601 duration for ODS time cells, e.g. "PT14H30M15S" or "-PT36H30M15.5S".
     *
     * @internal
     */
    public static function formatIsoDurationComponents(
        bool $negative,
        int $hours,
        int $minutes,
        int $seconds,
        int $microsecond = 0,
    ): string {
        // A zero duration is never negative.
        if ($negative && $hours === 0 && $minutes === 0 && $seconds === 0 && $microsecond === 0) {
            $negative = false;
        }
        $secondsString = (string) $seconds;
        if ($microsecond > 0) {
            $secondsString .= '.' . str_pad((string) $microsecond, 6, '0', STR_PAD_LEFT);
        }
        return ($negative ? '-' : '') . "PT{$hours}H{$minutes}M{$secondsString}S";
    }

    /**
     * ISO-8601 duration for a Time\Duration (ODS writer).
     *
     * @internal
     */
    public static function formatIsoDuration(\Time\Duration $duration): string
    {
        $c = self::durationComponents($duration);
        return self::formatIsoDurationComponents(
            $c['negative'],
            $c['hours'],
            $c['minutes'],
            $c['seconds'],
            $c['microsecond'],
        );
    }

    /**
     * Parse an ISO-8601 duration (as stored in ODS office:time-value) into
     * its components.
     *
     * Only the spreadsheet-relevant subset is accepted:
     *
     *     -?P[nD][T[nH][nM][n[.ffffff]S]]
     *
     * Every part is optional (at least one must be present) and the T is
     * required only when a time component is present; the optional fraction is
     * limited to six digits, the whole string must be consumed, and a leading
     * minus is supported. Any other component (Y, M-as-month, W) or trailing
     * garbage is rejected.
     *
     * Out-of-range components are normalized upward (PT90M parses as 1h30m),
     * and a negative zero parses as positive zero.
     *
     * @return array{negative: bool, days: int, hours: int, minutes: int, seconds: int, microsecond: int}
     * @throws InvalidArgumentException On malformed or unsupported input.
     * @internal
     */
    public static function parseIsoDuration(string $value): array
    {
        if (
            preg_match(
                '/^-?P(?:(?<days>\d+)D)?(?:T(?:(?<hours>\d+)H)?(?:(?<minutes>\d+)M)?(?:(?<seconds>\d+(?:\.\d{1,6})?)S)?)?$/D',
                $value,
                $matches,
                PREG_UNMATCHED_AS_NULL,
            ) !== 1
        ) {
            throw new InvalidArgumentException("Invalid ISO 8601 duration: {$value}");
        }

        $hasComponent =
            $matches['days'] !== null
            || $matches['hours'] !== null
            || $matches['minutes'] !== null
            || $matches['seconds'] !== null;
        if (!$hasComponent) {
            throw new InvalidArgumentException("Invalid ISO 8601 duration: {$value}");
        }

        $seconds = 0;
        $microsecond = 0;
        if ($matches['seconds'] !== null) {
            [$secondsPart, $fractionPart] = array_pad(explode('.', $matches['seconds']), 2, '');
            $seconds = (int) $secondsPart;
            if ($fractionPart !== '') {
                $microsecond = (int) str_pad($fractionPart, 6, '0');
            }
        }

        $days = $matches['days'] !== null ? (int) $matches['days'] : 0;
        $hours = $matches['hours'] !== null ? (int) $matches['hours'] : 0;
        $minutes = $matches['minutes'] !== null ? (int) $matches['minutes'] : 0;

        // Normalize out-of-range components (external files may carry e.g. PT90M).
        $minutes += intdiv($seconds, 60);
        $seconds %= 60;
        $hours += intdiv($minutes, 60);
        $minutes %= 60;

        $negative = str_starts_with($value, '-');
        if ($negative && $days === 0 && $hours === 0 && $minutes === 0 && $seconds === 0 && $microsecond === 0) {
            $negative = false;
        }

        return [
            'negative' => $negative,
            'days' => $days,
            'hours' => $hours,
            'minutes' => $minutes,
            'seconds' => $seconds,
            'microsecond' => $microsecond,
        ];
    }
}
