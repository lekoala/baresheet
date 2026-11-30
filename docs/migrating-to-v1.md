# Migrating from 0.9 to 1.0

- Concrete XLSX and ODS readers now return native values by default. Numbers are
  returned as `int` or `float`, booleans as `bool` and dates as
  `DateTimeImmutable`. Time and duration cells return canonical strings.
  `Baresheet::read()` and `Baresheet::readString()` keep a format-agnostic
  canonical-text default; pass `stringifyValues: false` for native values there.
- XLSX and ODS writers now retain numeric-looking PHP strings as spreadsheet
  text. Pass a PHP number to write a numeric cell.
- CSV writing now uses the same associative-row contract as XLSX and ODS. The
  first associative row generates a header, following rows are aligned by key,
  and unknown keys throw `WriteException` instead of being written in the wrong
  columns.
- `strict` applies to writers in all formats. Positional rows must have the
  expected width; associative or hierarchical rows must exactly match the
  expected keys or terminal paths.
- `writeFile()` writes exactly the requested path and no longer appends the
  writer extension. `output()` still completes download filenames for HTTP
  convenience.
- `Transform::castStrict()` now validates integer/float lexemes, integer
  ranges, finite floats, and ISO calendar dates strictly instead of relying on
  PHP's permissive numeric and date parsing.
- `CsvReader::$eol` was removed; end-of-line output remains a `CsvWriter` and
  `Options` concern.
- Low-level `Spread` methods tagged `@internal` are implementation details and
  are not part of the stable 1.x API contract.

Enable each option explicitly where needed.

```php
use LeKoala\Baresheet\Baresheet;
use LeKoala\Baresheet\Options;

$rows = Baresheet::read('input.ods', new Options(stringifyValues: false));
Baresheet::write([['42', '0042']], 'output.xlsx', new Options(inferNumericStrings: true));
```

`stringifyValues: true` produces [canonical CSV text](value-types.md#canonical-csv-text)
and is the facade-read default. For example, an ODS timestamp of `2026-08-13T14:30:15` becomes
`2026-08-13 14:30:15`, `PT36H` becomes `36:00:00`, and blank cells become
`''`. XLSX numeric cells use their own type and number format, so an unstyled
number in a date column remains a number before stringification.

`inferNumericStrings: true` restores inference for canonical decimal strings
within its precision limit. A string like `"42\n"` is always written as text.

## Upgrading spread-compat

The `spread-compat` adapters currently require Baresheet `^0.9`. When
adding 1.0 support, set `stringifyValues: false` explicitly in both adapters
to preserve their native-value pass-through contract. Update the XLSX
`testNativeDates` and `testNativeDurations` expectations to use
`DateTimeImmutable` for dates and integers for numeric cells. Keep
`inferNumericStrings: false` explicit in both writers to preserve PHP strings.
Existing `forceText` and XLSX `columnFormats` checks pass against the 1.0
defaults.
