# Changelog

All notable changes to Baresheet will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/)
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.1.0] - 2026-12-18

### Added

- Configurable `compressionLevel` for XLSX and ODS writers: available on
  `Options` and as a writer property, accepting `-1` (zlib default) to `9`
  with a default of `6`. Lower levels write faster at the cost of larger files.
- Explicit `compressionLevel` validation in `Options` and documentation of the
  speed/size trade-off.

### Changed

- XLSX and ODS readers now keep libxml internal error handling active for the
  reader session and suspend it only around yielded rows, instead of toggling
  and clearing the global error queue on every XML node.
- XML escaping accepts lazy error contexts; XLSX and ODS writers no longer
  build per-cell error context strings or cell addresses for plain strings.
- Development tooling updated to Mago 1.67 and PHPStan 2.4.

### Performance

- Faster XLSX and ODS reading and ODS writing on large streaming workloads
  (no output format changes or memory increase).

## [1.0.0] - 2026-11-30

### Added

- First stable 1.x release.
- Native value support for concrete XLSX and ODS readers (numbers, booleans,
  dates/times/durations), while the `Baresheet` facade reads canonical CSV text
  by default for format-agnostic one-shot reads and conversions.
- Unified associative-row writer contract across CSV, XLSX and ODS, including
  strict writer validation and explicit header schemas.
- Optional conservative numeric inference for XLSX/ODS writers via
  `inferNumericStrings`.
- Strict casting validation in `Transform::castStrict()`.

### Changed

- XLSX and ODS writers retain numeric-looking PHP strings as text by default.
- `writeFile()` writes exactly the requested path; `output()` still completes
  download filename extensions.
- `CsvReader::$eol` was removed; end-of-line configuration remains on
  `CsvWriter` and `Options`.
- Low-level `Spread` methods marked `@internal` are not part of the stable 1.x
  API contract.

See the [1.0 migration guide](docs/migrating-to-v1.md) for details.

[1.1.0]: https://github.com/lekoala/baresheet/compare/1.0.0...1.1.0
[1.0.0]: https://github.com/lekoala/baresheet/releases/tag/1.0.0
