# Independent restock V2.1 UAT corrections R8.3A–F
Owner authorization: explicit "冻结这次 UAT 修正范围，集中执行 R8.3A–R8.3F".
Scope: PR #1082, prior candidate 330d3d76. No production deploy, no SCM redesign, no new master-data table.
- A: safe reference-based XLSX name; native Chrome download (not Playwright GUID) and actual spreadsheet reopen.
- B: opt-in import of positive existing warehouse recommendation, preserve existing user quantities and no duplicate SKU.
- C: one physical carton per PL row, mixed SKU quantities inside the same row, GlobalGrid v2; modal editing; frozen frontend rows and workbook from PackingListRows.
- D/E: read approved existing product packaging facts first, reuse existing product_parameter_submissions register for explicit restock_ref (unreviewed) observations; missing-only, audited, on V2 final, no approved writes, no mixed/partial carton promotion. Different pack size does not inherit another case's dimensions. Product logistics grid exposes reference source; no change to shipping-rate approval. No guessed units.
- F: isolated SQLite tests, native browser downloads and workbook reopen, real owner UAT pending, CI exact head required.
- Existing V1/V2 snapshots remain immutable. No original factory image/OCR or review workflow.
Release remains blocked until updated candidate CI and Owner UAT PASS; no production database changes.
