# Value Types

Concrete XLSX and ODS readers use native PHP values by default
(`stringifyValues: false`). The `Baresheet::read()` and `Baresheet::readString()`
facade methods default to canonical text instead; pass `stringifyValues: false`
explicitly when using the facade and native values are required.

## Reading

| Spreadsheet   | PHP                                    |
|---------------|----------------------------------------|
| text          | `string`                               |
| number        | `int\|float`                           |
| boolean       | `bool`                                 |
| date/datetime | `DateTimeImmutable`                    |
| time          | canonical string (`HH:MM:SS[.ffffff]`) |
| duration      | canonical string (`H:MM:SS[.ffffff]`)  |
| blank         | `null` or `''`                         |

Spreadsheet numbers can change PHP representation across a round-trip.
For example, `12.0` reads back as `12` and numeric `-0` reads as integer zero.
In native mode, blank cells can yield `null` or `''` depending on how the
format encodes the cell or represents a gap in a row.

### Canonical CSV text

`new Options(stringifyValues: true)` makes XLSX and ODS readers decode each
cell as usual and return the text Baresheet uses for CSV exports of the
decoded value, regardless of display choices such as currency symbols,
percentages, thousands separators and custom date patterns. This is the default
context for facade reads, while concrete readers default to native values.

| Decoded value                 | Text                    |
|-------------------------------|-------------------------|
| String `"00123"`              | `"00123"`               |
| Integer `123`                 | `"123"`                 |
| Float `0.1`                   | `"0.10000000000000001"` |
| Boolean `true` / `false`      | `"1"` / `"0"`           |
| Blank or missing cell         | `""`                    |
| Date or date/time at midnight | `"2026-08-13"`          |
| Date/time                     | `"2026-08-13 14:30:15"` |
| Time of day                   | `"14:30:15"`            |
| Duration                      | `"36:00:00"`            |

Floats use up to 17 significant digits and a decimal point. Very small and
very large values can use exponent notation. Date/time text omits fractional
seconds. Times and durations keep fractional seconds when present. The
contract applies to cells in emitted rows. In CSV, an empty field in a record
reads as `''`. A physically blank CSV line reads as `[null]` when retained
with `skipEmptyLines: false`, and missing CSV columns can be padded with
`null` during column mapping.

### Rich values (XLSX)

Excel stores data types such as Geography or Stocks as *rich values*: the cell itself only caches `#VALUE!` and points (`vm`) to separate parts under `xl/richData/`. The XLSX reader resolves such a cell to the value Excel shows in it:

1. the rich value's `fb` fallback, typed like an ordinary cell (number, text, boolean, error);
2. otherwise its `_DisplayString` (the entity name, e.g. `Belgique` for a Geography cell).

The entity's properties (population, capital...) are not exposed. A cell that cannot be resolved (missing parts, no fallback, no display string) keeps its cached text `#VALUE!`. Only the rich value parts declared in the workbook relationships are read; `rdrichvalue.xml` is streamed and decodes only the values referenced by cells.

### Numeric precision

When writing numbers, Baresheet serializes floats with 17 significant digits so the `double` value round-trips exactly, regardless of PHP's `precision` ini setting or the active `LC_NUMERIC` locale.

Two downstream limits apply:

- **Excel stores at most 15 significant digits.** A float with more digits is written faithfully but Excel rounds it for storage and display. This is expected for `float` values, which are IEEE doubles anyway.
- **Large PHP integers above `2^53` are not exact in Excel.** Excel parses numeric cells as doubles, so a PHP `int` such as `9_007_199_254_740_993` (= `2^53 + 1`) loses the digits beyond the 15th — an exact round-trip is not guaranteed. Keep long identifiers (order numbers, IDs) as **strings** to preserve them.

## Writing

| PHP                 | Spreadsheet                |
|---------------------|----------------------------|
| `string`            | text by default            |
| `int\|float`        | number                     |
| `bool`              | boolean                    |
| `DateTimeInterface` | date/datetime              |
| `null`              | blank                      |
| `TimeValue`         | time (explicit marker)     |
| `DurationValue`     | duration (explicit marker) |
| `Time\Duration`     | duration (when available)  |
| other `Stringable`  | text                       |

Any other value (a raw PHP array, a resource, a non-`Stringable` object) throws a `WriteException` in every writer, including with `forceText` or a text column format. A nested array is never silently written as an empty cell: arrays already carry structural meaning for rows and hierarchical headers.

```php
use LeKoala\Baresheet\Value\TimeValue;
use LeKoala\Baresheet\Value\DurationValue;

$writer->writeFile([
    [
        'opening_time' => new TimeValue(9, 30),
        'elapsed' => new DurationValue(hours: 36, minutes: 30, seconds: 15),
    ],
], 'report.xlsx');
```

`TimeValue` and `DurationValue` are optional writer markers: a caller who never uses them never sees them. The readers never inject Baresheet objects into ordinary rows — `DateTimeImmutable` is standard PHP.

A read followed by a write preserves the text of times and durations. To
write that text back as a typed spreadsheet cell, supply a `TimeValue`,
`DurationValue` or `Time\Duration` as appropriate.

Set `inferNumericStrings: true` to write canonical decimal strings such as
`"42"` and `"-12.5"` as numbers. The heuristic accepts up to 15 significant
digits. Strings with leading zeros, exponents, a leading plus or whitespace
(including a final newline) remain text.

## Timezone-Free Civil Values

Spreadsheet dates are **timezone-free civil values**: an offset present in the source is used for validation only and is not part of the round-trip contract.

## Microsecond Precision

Baresheet encodes temporal values to microsecond precision within the limits
of the format. XLSX uses floating-point day fractions, whose resolution
depends on the date. The default time and duration formats display whole seconds.

The text form of a date (CSV cells, `stringifyValues`, `forceText`, text column
formats) is `Y-m-d` or `Y-m-d H:i:s` and drops sub-second digits. An external
XLSX producer may round a serial's day fraction and place it just before or
after the intended second. Text conversion uses the decoded date/time.
To keep the decoded fractional seconds in text, format the value yourself
with `$date->format('Y-m-d H:i:s.u')`.

A `Time\Duration` carrying sub-microsecond precision is truncated toward zero (`999` nanoseconds → `0` microseconds). On PHP < 8.6, install `symfony/polyfill-time` if you want to write `Time\Duration` values.

## 32-bit PHP

Baresheet supports 32-bit PHP for normal temporal reading and writing. The
internal `TimeValue::fromMicroseconds()` and `toMicroseconds()` methods require
64-bit integers.

## Excel Number Formats

XLSX dates are identified from their cell number format. A numeric Excel serial stored with the `General` format cannot reliably be distinguished from an ordinary number, so it is read back as a raw value.
