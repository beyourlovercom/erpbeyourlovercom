# ERP1 Logistics Cost Control V1.2 — 2026-12-15

## Owner acceptance / reference

Owner approved the interactive design ERP-Logistics-Cost-Control-V1.2.html.
Reference SHA-256: 69d90d48b837a8c5e24766cab58f332d6f51c92612229450106efbcac92173fe.
Business scope: ERP1 only. Accounting > 物流费用统计. Reuse authenticated ERP
layout, existing finance visibility, carrier billing evidence, Woo connection,
canonical order lineage, and FX reference settings. No ERP2 or fulfillment changes.

## Frozen calculation contract

* Source A (ERP) and source B (logistics uploaded invoices + directly read website
  sales) are independent; never sum A+B. Show B-A only on matching month/scope/FX.
* Customer fulfillment cost = attributable last-mile/fulfillment fees + USD 1.50
  per actual physically shipped product unit, including domestic and overseas,
  every region and customer/KOL orders. Use one identity per physical fulfillment
  line, not fee rows; multi-fee invoices cannot multiply quantity. Do not copy
  prior $1 warehouse-only accounting charges into this management calculation.
* KOL expenses are marketing, separate from customer numerator.
* Customer ratio target strictly below 20%; denominator paid site sales less
  refunds and collected taxes. Missing sales/FX/fees/units is not zero.
* Domestic 4PX total budget CNY 15,000/month inclusive of customer and KOL;
  separate verified channel identity from Speeda aggregate. Budget is advisory
  only; it cannot veto order processing or external fulfillment.
* Actual ocean charges separately reported; do not include in the numerator on
  top of standard allocation. Restock air and internal/unclassified charges
  separately reported as in approved UI pending final accounting attribution.
* Use existing FX reference service, retain effective period/rate/source and
  avoid overwriting posted accounting FX or historical profit costs.
* Distinguish shipping month, billing month, paid month, and cross-month
  adjustment. Record all source identities, charge type, evidence, and exclusions.

## Current implementation / limits

R0: origin/main inspected at 170574b40a04b3f5cb24a2ecfa3b4bb252959973.
Existing relevant code: ShipmentFreightEvidenceReader, ActualShipmentCostSummary,
WarehouseBillingCenter, CarrierBillingImportService/CarrierBillingFileReader,
OrderAnalysisService, FxReferenceSettingsService, WooCommerceOrderGateway.
CarrierBillingFileReader is first-sheet-only; cannot ingest the actual multi-sheet
department invoices as a complete workbook without an explicit parser extension.
The October/November examples have different headers, merged big-cargo detail,
cross-month charges, multiple fee types on one tracking, and inflated worksheet
dimensions. The November department has at least one non-007 row. Do not trust
sheet dimension or sum subtotal rows. Do not classify fee ownership by guess.

R1: normalized calculation service and isolated unit tests. Exact CNY fen;
independent fee/physical quantity identities; missing values explicitly visible.
The adapter must enforce completeness, one billing/fulfillment identity, same
month/scope/rate for comparison and distinguish verified 4PX from other carriers.
No database, route, menu, website read, or production mutation in this foundation.

## Remaining implementation / mandatory acceptance

R2: ERP source read model with canonical root/child and actual shipment evidence,
unknown shipping fees, duplicate tracking, quantities, reference FX, date basis,
and paid site revenue. Validate against real ERP month read-only.
R3: private original invoice upload, explicit preview then publish monthly version;
extend existing bounded XLSX reader to enumerate all worksheets and classify
headers, preserve source sheet/row and charge identity, totals, duplicates,
department, cross-month and unmatched exceptions. Idempotent version/actor audit.
Separate source-B bill completeness (including overseas warehouse tail-mile).
R4: existing Woo read-only connection; authoritative paid-date cohort, refund/tax
scope, pagination coverage, snapshot/failure reporting. No write to Woo. Never
present creation-date query as complete paid-date cohort.
R5: authenticated Inertia/Vue page matching approved HTML; source A/B/compare,
month and detail filters, trend, budget, customer/KOL, independent costs,
upload/preview/version/refresh/export/settings. No sample data in live mode.
R6: permissions and server-side scope; protect original bills, financial records,
export, and settings. Existing Guides module with Chinese manual and synthetic
screenshots. Budget warnings do not affect fulfillment actions.
R7: reconcile real October and November raw workbook totals, cross-month and
repeat-fee checks, site revenue and all warehouse coverage. Tests: split/replacement
quantity, multi-currency, zero/unknown revenue, zero/unknown fee, retry, repeated
invoice, rollback, protected permissions. Browser UAT, regression, CI.
R8: separate production approval, current runtime reconciliation, migration backup
(if applicable), bounded candidate, health checks, actual production readback,
guide publication and rollback evidence. No automatic release from this draft.

Do not mark incomplete integration or unverified production behavior PASS.

## R2–R6 candidate checkpoint

Implemented isolated ERP shipment/financial reader, multi-sheet XLSX charge reader,
private immutable-source bill archive with draft/publish and duplicate-file protection,
prior-month candidate duplicate detection, bounded Woo read-only sales observation,
Inertia page and separate upload-only route. Existing accounting and logistics
entry points are reused, without changing frozen navigation. The page labels
ERP imported revenue as ERP scope, not authoritative complete site revenue.
Actual head-leg charges are independent; all quantities use the approved USD
1.50 per product management rule. Nothing posts into order financials.

Tested in isolated SQLite with identical composer.lock dependency bundle,
explicit worktree base and local autoload: 8 PHPUnit tests, 55 assertions PASS.
Vue SFC parse/script/template compilation PASS. Initial test harness failures
were stale dependency worktree paths and missing Vite manifest; corrected before
the successful isolated run. No production database or website write.

Not release-ready: site paid-date provider coverage remains unverified (bounded
query result is deliberately provisional); source B settlement-month data is not
yet comparable with ERP shipment-month; complete overseas tail-mile bill
coverage, canonical quantity evidence for historical/split shipments, actual
10/11-month workbook import/replay, and live API proof remain. Current page
does not yet implement all approved historical charts, KOL owner breakdown,
editable settings, or complete budget forecast. Guides source draft exists;
actual illustrated browser UAT and formal guide publication remain pending.
Keep PR draft; no merge/deployment until remaining R2–R6 and R7 gates pass.

## R2.1–R7 checkpoint — 2026-12-15

Read-only production evidence: active release erp-speeda-v21-pr1189-170574b4-20261215.
Candidate reader run against existing runtime (no migrations, no ledger or Woo writes).
October: 22 current shipments, 1 current actual bill, 1 historic attempt; candidate
23 fee rows, 1 known. ERP imported known sales CNY 245383.00 with 3 exceptions.
November: 220 current shipments, 3 current actual bills, 26 historic attempts;
candidate 248 fee rows, 5 known. ERP imported known sales CNY 260200.96 with 3
exceptions. Historic quantities/identities not inferred from present-day items.

Direct Woo paid cohort (Asia/Shanghai, current refund state, current ERP FX):
Oct 398 payments, 769 candidates, 8/8 pages, known CNY 248522.67;
Nov 436 payments, 855 candidates, 9/9 pages, known CNY 257474.31.
All candidate pages stable; both months have 3 paid-status review records.
Tax-bearing refund detail was read via GET and resolved; no missing FX.
These are known amounts, not certified final sales. No snapshot persisted to prod.

Reused existing applied overseas warehouse bill rows by charge date; October
US-LA 336 / DE 178 rows (392 owner reviews), November none. Do not duplicate
domestic-b007 applied batches and uploaded original department bill. Mixed
settlement/charge/shipment dates must remain explicit; full coverage unavailable.

Original conversation workbooks directly examined in model container: Oct 8
worksheets, raw total CNY 49074.027 rounded 49074.03; Nov 11 worksheets,
38326.76. Oct Speeda row 84 missing tracking (51.43) is a retained review,
not discarded; fractional-cent handling rounds cumulative sheet totals.
Actual original XLSX files were not imported through remote PHP endpoint;
fixture parser tests cover structure, missing tracking and precision, not full
original-file integration. Non-007 exclusion remains explicit.

Added trend query, budget extrapolation, KOL owner ID breakdown and local
scenario settings (not changes to approved standards). Historical snapshots
retain immutable source evidence; migration rollback refuses populated table.
Lifecycle registry missing-entry failure identified and fixed locally.
Focused 11 PHPUnit tests / 66 assertions PASS. Full browser UAT, exact original
upload replay, complete all-warehouse bills, owner and payment exceptions,
confirmed same-period reconciliation and latest CI remain release gates.

## R7.1 final UAT / R8 release gate — 2026-12-15

Prior GitHub head d1d63ce6: 10/10 checks SUCCESS. Integrated main through
0c52bd5d (PR1194), no merge conflicts. Production active release verified
erp-speeda-readback-pr1194-0c52bd5d-20261215. No production migration or write.

Exact original files on China Mac (SHA-256 matches conversation uploads):
* Oct 63bfc8679feaf2d092ab64817869acd8d06e2486ee8d234d65e5f4485b744853:
  8 sheets, 342 charge rows, CNY 49074.03, no blocking parse errors, 1 identity
  warning (Speeda row 84 missing tracking; CNY 51.43 retained).
* Nov 475da68407bbd14d8383769ceacc719e684a7faa81be4d5e78bbf17e1dd2c73e:
  11 sheets, 263 charge rows, CNY 38326.76, no parse errors/warnings.
* Independent original bill audit: 4PX Oct CNY 31285.36 (247 rows), Nov
  CNY 20602.88 (168 rows). One November non-007 charge CNY 38 excluded.
  Matching October/November tracking tokens identify the same Dongxiang
  shipment but different fee categories/amounts, not an exact duplicate charge.
* Exact original HTTP upload/preview, SHA archive, repeat idempotency, operator
  forbidden publish, finance confirmation, Inertia report read and ledger
  isolation passed in disposable in-memory SQLite (1 test / 64 assertions)
  on d1d63ce6. Original files not copied to git or production.

Candidate improvements: reject source-declared month mismatch and already
archived original in a different month; prevent page actions on an unqueried
month; unique same-order/tracking/category matched charge differences; coverage
gated by aligned ERP physical cohort and exact bill identity rather than
permanently false. Never assert full historical period on missing evidence.

Latest merged candidate 479e797b: 16 focused PHPUnit tests / 94 assertions PASS,
lifecycle contract PASS. Full Vite build and actual Chromium browser scenario
PASS (operator upload/repeat, finance publish, dual sources, filter/export,
trend, scenario and mobile); disposable runtime cleanup PASS. Guide source and
actual synthetic-only browser image; guide importer dry run/publish/idempotency
and preserve human edits tested. No production guide publication yet.

R8 HOLD: live aggregate readback still Oct 22 current shipments / 1 with actual
bill / 1 historical attempt; Nov 220 / 3 / 26. Applied overseas bill rows by
charge month Oct US-LA 336 / DE 178; Nov zero, despite actual Nov shipment
records US-LA 46, DE 26, US-NY 17, US-SM 9, CA 6. Do not invent missing fee or
historic quantity evidence, or relabel paid-status exceptions as settled.
Source B and full historical dual-source reconciliation remain uncertified.
Keep draft, do not run production migration, merge, or publish guide before
approved release gate. New head CI must be checked independently of d1d63ce6.
