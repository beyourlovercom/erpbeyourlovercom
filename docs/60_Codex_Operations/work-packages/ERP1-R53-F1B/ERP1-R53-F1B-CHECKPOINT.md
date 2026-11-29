# ERP1 R5.3 F1-B — field mapping checkpoint

Scope: ERP1 only, PR #918; schema/code basis main 34b2fb314ba78189d329ddb8510422dedd5f65bc. The prior inventory document is the basis. This checkpoint does not implement an executable field registry, alter permissions or deploy a runtime.

## Evidence and coverage

- PHYSICAL-FIELD-LEDGER: 2,552 distinct table.column rows from 198 migrated SQLite tables. Each retained with its actual source, datatype, nullability and review status. 21 tables / 302 fields have explicit Chinese label, source path and cardinality (298 scalar/list semantic candidates, 4 structured fields requiring expansion). 1,219 unresolved relationship/semantic candidates, 1,020 unresolved order relevance records, 11 security-review records. These are not exclusions or final user-visible column counts.
- SOURCE-KEY-LEDGER: 2,943 file/key pairs from 94 source files, 1,536 distinct literal keys. 49 source/key pairs marked semantic candidates; 2,894 still unreviewed. Literal keys can include non-business/UI metadata. Dynamic keys and nested provider JSON are not fully enumerated.
- DERIVED-FIELD-MAPPING: 57 explicit semantic candidates with source file and display rule. Some candidates are named in the service but not captured by the prior literal-return-key scan; some overlap by semantics. Deduplicate only after authority and meaning are verified, never by name alone.

## Permission evidence

- Orders master and generic order detail routes use orders.view; existing trash visibility requires system.permissions.manage. The master query and KolOrderAccessScope preserve KOL owner-only and parent-derived scope. No new row scope is granted.
- Finance order detail and analysis routes require analysis.view; accounting dashboard requires accounting.view. Raw financial fields are reviewed against analysis.view, without removing existing authorized operational amount/date and source-status projections. Existing prices and recipient field access differ by route; require role-by-field verification before setting final gates. The ledger permission_review column is a review note, not authorization code.
- Do not send forbidden field values or raw provider payloads. Audit potential credential-like names individually; do not silently classify ordinary business IDs as secrets.
- Preserve source distinctions: stored workflow vs canonical effective status, routing vs physical shipment warehouse, raw SKU vs verified warehouse SKU, original item snapshot vs live product. Current, previous attempt, parent, original child and replacement must have explicit row context. Use ordered keyed lists for 1:N, not the first arbitrary record or an invented total. Retain missing values as null. Currency and units must travel with monetary/measurement fields.

## Remaining gates

F1-B remains open: 2,250 physical columns outside the 302 explicit mappings still require individual resolution, including the 1,020 other-schema records and 11 security-review records. The 4 structured fields within the 302 and further JSON fields need safe subkey expansion. Review all 2,894 unresolved file/key pairs, actual production MySQL schema (metadata only), field-level permission parity, authoritative query paths and server-side sort/filter. Do not treat all database fields as order fields or restrict business fields by page. No implementation before coverage and authorization are verified.

Main advanced 18 commits from the migration branch's common base d516c888; three overlapping pages Domestic/Index, Oversea/Show, Orders/Master require minimal-diff integration before any functional changes. Preserve scrollbar fix a52b9a04. 007windows and Production remain unchanged.
