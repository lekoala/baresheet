# Public API in Baresheet 1.x

The entry points below follow semantic versioning, including method parameter
names used by named arguments, option names, and the defaults documented for
each option.

## Reading and writing

| API               | Methods                                         |
|-------------------|-------------------------------------------------|
| `Baresheet`       | `read`, `readString`                            |
|                   | `write`, `writeStream`, `writeString`, `output` |
|                   | `getReader`, `getWriter`                        |
| `ReaderInterface` | `readFile`, `readString`                        |
| `WriterInterface` | `writeFile`, `writeString`, `writeStream`       |
|                   | `output`, `outputStream`                        |
| `CsvReader`       | `readStream`, `detectSeparator`                 |
| `XlsxReader`      | `getBuiltInFormatCode`, `isDateTimeFormatCode`  |
| `CsvWriter`       | `writeToStream`                                 |

The reader interface methods both return generators. `CsvReader`, `XlsxReader`
and `OdsReader` accept `?Options` in their constructors and expose the reader
methods and mutable options for their format. `CsvWriter`, `XlsxWriter` and
`OdsWriter` also accept `?Options` and expose their writer methods, mutable
options and `MIMETYPE`.

## Configuration and utilities

| API                   | Supported surface                                              |
|-----------------------|----------------------------------------------------------------|
| `Options`             | Constructor parameters, mutable properties, `applyTo`          |
| `HeaderSchema`        | `fromFlatHeaders`, `fromRows`, `fromDefinition`, `fromHeaders` |
|                       | `columnNames`, `columnCount`, `paths`, `indices`               |
|                       | `checkRequiredColumns`, `select`, `rename`                     |
|                       | `mapRow`, `flattenRow`, `headerRows`                           |
| `Meta`                | Constructor, metadata properties, `fromArray`                  |
| `Bom`                 | Cases and byte values                                          |
|                       | `Utf8`, `Utf16Be`, `Utf16Le`, `Utf32Be`, `Utf32Le`             |
|                       | `length`, `encoding`, `isUtf8`, `isUtf16`, `isUtf32`           |
|                       | `tryFromSequence`, `fromSequence`                              |
| `Transform`           | `trim`, `nullAs`, `boolAs`, `map`, `mapRows`, `filter`         |
|                       | `cast`, `chunk`, `slice`, `castStrict`                         |
| `Value\TimeValue`     | Constructor, read-only properties, canonical string form       |
|                       | `MICROSECONDS_PER_DAY`                                         |
| `Value\DurationValue` | Constructor, read-only properties, canonical string form       |

See the [options table](../README.md#options) for defaults and format support.

## Exceptions

| `Exception` class            | Additional properties |
|------------------------------|-----------------------|
| `BaresheetException`         | —                     |
| `InvalidDocumentException`   | —                     |
| `InvalidRowException`        | `row`, `column`       |
| `MissingColumnException`     | `columns`             |
| `SheetNotFoundException`     | —                     |
| `UnsupportedFormatException` | —                     |
| `WriteException`             | —                     |

## Spread helpers

- Workbook inspection and coordinates use `getExtensionForContent`,
  `getProperties`, `getSheetNames`, `columnIndex`, `columnLetter` and
  `cellAddress`.
- Numeric and text conversion use `isNumericCellValue`, `parseNumericValue`,
  `serializeFloat` and `stringifyValue`.
- Temporal conversion uses `utc`, `parseIsoDate`, `excelDateToString`,
  `excelDateToImmutable`, `dateToExcel`, `isDateTimeFormatCode`,
  `excelTimeToTimeValue`, `excelTimeToString`, `timeToExcel`,
  `stringifyDuration`, `durationToSerial` and `durationSerialToString`.
- Stream and path helpers include `getTempFilename`, `getMaxMemTempStream`,
  `getInputStream`, `getOutputStream`, `isSafePath`, `ensureExtension`
  and `outputHeaders`.
- Document helpers include `zipError`, `zipGetData`, `safeXml`,
  `escapeXml`, `escapeXmlAttr` and `validateSheetName`.

Types in `LeKoala\Baresheet\Internal` and members tagged `@internal` may change
between releases. This applies even when PHP visibility allows direct calls.

See [value types](value-types.md) for the read/write contract and
[streaming](streaming.md) for resource ownership and failure behavior.
