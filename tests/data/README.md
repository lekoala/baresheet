# Spreadsheet fixture provenance

| Fixture | Producer and source | Coverage |
| --- | --- | --- |
| `rich-geography.xlsx` | Microsoft Excel Online, identified by `docProps/app.xml` in the workbook | Geography linked entities and display-text fallback |
| `date.ods` | LibreOffice Calc 25.8.1.1, identified by `meta.xml` | Dates, datetimes and time of day |
| `date.xlsx`, `duration.xlsx`, `duration-zero.xlsx` | LibreOffice Calc 25.2.2.2, identified by `docProps/app.xml` in each workbook | Excel serial dates, formatted values and sparse cells |
| `iris-google-doc.xlsx` | Google Sheets XLSX export from the [readxl test suite](https://github.com/tidyverse/readxl/blob/83af028bcc577d23b01c4a1f47d2dfc314497253/tests/testthat/sheets/iris-google-doc.xlsx), copied byte for byte under the [readxl MIT license](readxl-LICENSE.md) | Shared strings and numeric cells in native and canonical text modes |
