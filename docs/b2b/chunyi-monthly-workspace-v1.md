# Chunyi monthly collaboration workspace V1.0 — draft delivery

- Existing active partner identity CHUNYI (CY). No new company, partner, order, finance ledger or Wallet account. Existing source order numbers and records unchanged.
- /orders/collaboration/cy redirects to /cy/order. Canonical existing order list/filter/import/export; fixed partner resolves the existing code server-side and overrides query tampering. Old collaboration list and Jenny remain unchanged.
- /cy/accounting and /cy/accounting/export require orders.view + accounting.view; no new staff permission grants. Read-only monthly preview/XLSX with four sheets. Draft report uses historical order line prices, actual shipment timestamp within selected UTC or Asia/Shanghai month, canonical ShipmentFreightEvidenceReader, confirmed USD bill > provisional MorePlus USD API > explicit per-order estimate. Default trial $12 estimate and $1 operation based on historical report; no approved November pricing revision established. No posted receivable, debit, refunds or settlement freeze.
- Derived/split/replacement, repeated tracking, non-USD goods or incomplete evidence are listed separately for manual review and excluded from totals; not a completed final-invoice workflow. FX for non-USD freight, approved historical fee revision, complete historical import and month close are outstanding. No automatic application of current B2B markup.
- Production read-only inspection (2026-12-11): 154 CY records; 55 November order dates; 11 UTC November shipments, 25 December shipments from November orders, 19 without shipped_at. Earliest order date November 24. 7 MorePlus provisional fees total $73.79, 4 without evidence $48 estimated, goods $308, operation trial $11, total trial $440.79. Four shipments cross the UTC/China month boundary. This is not a full-month verified final statement.
- Original template: 007春意2026年10月跨部门结算单-品名补全.xlsx (10月财务订单明细). Existing October figures and past records not changed.
- Local isolated tests: fixed scope under conflicting query parameter, finance authorization, UTC/China boundary, XLSX four-sheet readback + exact long source-order-number string, no wallet postings, legacy collaboration import regression. 8 tests / 196 assertions; typecheck/build pass.
- Production release not authorized as part of this draft; CI and browser UAT are separate gates.

## R1–R5 implementation / owner correction — 2026-12-11

Owner explicitly confirms **USD 12 per order** for missing tail freight; never use USD 10 historical default. Fixed in server calculation and read-only input. Product cost is historical line price × quantity, no current B2B markup. Customer operation fee defaults to trial USD 1/order; separate per-order audited override retains actor, reason, cents and time, and archived or split orders cannot be edited. No automatic posting. Internal MorePlus fulfillCharge includes packing per owner and is not added as an extra charge.

Three original workbooks inspected in conversation storage:
- July, 111 detail rows, 1 repeated order reference; SHA256 af4e49e3e7a417b48a42d9282d47addfacc7093dadbb45c59cb6b3fc128c4ba2.
- September, 138 detail rows, 1 repeated order reference; SHA256 76cc594dd2b97be6621e14de0f6c9127cd79b6dad81821e14f9f7ba36ddccaec.
- October, 88 detail rows, 1 repeated order reference and 1 repeated tracking; SHA256 55b4e315eb8c37c464b71a2c85e5948fa3e827905276610f3170256867312dd5.
All 337 source rows have textual identifiers compatible with archive validation; duplicates are preserved as source facts, not silently deleted. Raw files with recipient information are not committed to git.

- R1 reconstruct original B3:G27 cover layout with correct Chunyi recipient, draft reference and formula-linked totals, original September 23-column financial detail and July warehouse bilingual evidence sheet; append evidence columns to distinguish API, original currency, invoice reference, snapshot, exceptions. No fourth sheet. Unknown transaction fields remain blank. Original warehouse document is not fabricated.
- R2 use historical original product/SKU, exact numeric amounts, per-SKU detail and exact text order/tracking IDs; multiple items charge shipping and operation on first row only, sum product costs on all rows; no recipient data in preview page, only authorized financial export.
- R3 fixed USD 12/order, independent operation trial input and audited per-order revision, no handling double charge; multi-item fee flagged pending review if not adjusted.
- R4 reuse confirmed bill > matched MorePlus API > estimate; evidence and provenance retained, non-USD/unavailable fees remain estimate pending review; no fabricated FX. Split/replacement and invalid physical records remain excluded for manual review.
- R5 private immutable XLSX archive with SHA256 verification and exact order/tracking index across months; same hash idempotent and cross-month mismatch rejected; repeated order/tracking flagged, historical hits excluded from draft with reason. Generated drafts rejected as historic originals. Write access requires existing orders.view + accounting.view + analysis.view, no role changes. No real original archived in production yet. Archive function tested on isolated XLSX fixture, exact 3 originals inspected separately in conversation storage.
- R6 full November regeneration and actual three-source archive ingestion, R7 browser UAT / exact-head CI / release remain pending. No new ledger, final settlement close, production migration or payment.
- Local tests 10 / 257 assertions, typecheck/build pass.
