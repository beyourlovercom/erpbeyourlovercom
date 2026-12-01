# ERP1 A-USPS-1–4 — official reference, actual bill, allocation, profit

Owner 2026-11-30 authorized incremental A scope in PR #919 comment 7267602220. Baseline origin/main 2f819f69 (PR #964). EXECUTION_PROVIDER: GPT_WEB for bounded deterministic integration fixes; isolated US Mac worktree and synthetic SQLite only. ERP2 and production excluded; no new rate engine, bill importer, finance ledger, data migration or auto-allocation authorization.

## Source contract and gate
- Official Notice 123 / price file: https://pe.usps.com/PriceChange (2026-10-04 time-limited commercial prices, final 2026-09-18; next 2027-01-17 revision listed as proposed at verification).
- https://postcalc.usps.com/DomesticZoneChart — actual warehouse origin ZIP; destination prefix and five-digit exceptions. Preserve exact non-overlapping mapping; missing, conflicting or unverified postal evidence must remain unavailable.
- https://pe.usps.com/text/dmm300/223.htm section 1.4.2 and https://pe.usps.com/text/dmm300/283.htm section 1.4.2: rectangular dimensions rounded UP individually to whole inches; only above 1728 in3, DIM divisor 139, whole-pound upward rounding and DIM charge cap 70 lb; actual overweight is rejected. Nonrectangular, special/cubic/flat-rate, nonstandard dimensions, hazardous fees and any missing surcharge coverage require separate verified rules; do not infer.
- Actual remote downloads of official final XLSX and ZIP returned HTTP 404; no file hash, workbook layout, production warehouse origin ZIP or complete zone chart verified. Do not insert fabricated prices or use synthetic fixtures as rate evidence. No approved/active rates.

## Incremental implementation and remaining gates
A-USPS-1 OPEN: obtain originals plus actual US-LA/US-NY and other eligible warehouse ship-from ZIP; preserve raw SHA-256 and official effective interval. Extend existing draft workbook parser/book registration, preview, versioned bands and zone import; no new tables or separate quote engine. Keep supplier and public commercial sources distinct; verified applicable warehouse agreement wins over public reference. Do not transplant Speeda LA contract to MorePlus.
A-USPS-2 PARTIAL: existing VersionedRateQuoteService now supports opt-in rounded-inch DIM and DIM-only cap; existing suppliers retain existing rules. Synthetic boundary regression passes. Priority service key 'priority'; exact Ground Advantage key 'ground_advantage'. Full tariff parser, weight bands, actual zone and surcharge handling remain open pending source validation.
A-USPS-3 PARTIAL / existing reuse: WarehouseBillImportService, WarehouseBillReconciliationService, MorePlusCostBridgeService and AccountingContinuousDeltaService already cover provider actual evidence and gated apply. Do not create another ledger. Speeda-US-NY apply is currently explicitly disabled; no bypass. Need real private bill evidence and precise shipment/tracking, service and currency matching, duplicate/split/reship negative cases, estimated-vs-actual differential; do not overwrite confirmed snapshot or expose private files.
A-USPS-4 PARTIAL: AllocationPlanCostConfirmation now resolves explicit Priority Mail aliases separately from Ground Advantage. Tests confirm synthetic reference in existing snapshot, unknown service unavailable, no financial cost entry created. Existing preview remains advisory and incomplete quote is not full total or auto-ranking. Actual confirmed warehouse bill must supersede estimate in existing Order Profit; new USPS-specific projection of confirmed allocation snapshot, true cost comparison and user UAT still open.

## Verification
Isolated quote/preview/MorePlus bridge/Accounting delta/Order Profit: 48 tests, 463 assertions, 2 skips, 0 failures. Two new focused synthetic tests: 10 + 11 assertions. Existing warehouse bill import/reconciliation: 11 tests, 163 assertions, 1 failure (history property billReconciliationHistory.0.reconciliation.status missing); identical failure reproduced on isolated pristine 2f819f69. Used copied existing build manifest solely to run HTTP assertions, not a new frontend build or browser UAT. PHP lint and diff check PASS. No actual provider writes, production DB access, new rate activation or production deployment. Keep PR draft; no merge before required checks and remaining source-dependent scope acceptance.

## 2026-11-30 source recovery and draft importer
Owner uploaded the exact final XLSX; SHA-256 4674cc49fac54a6193e4f521b11138668a5d66d989aa88edc5a857757fe42645, same hash on China Mac Downloads. 49 worksheets; PM Comm A14:J84 (639 prices) and USPS Ground Advantage Comm A6:J9/A11:J80 (666 prices), 18 service/zone components, total 1,305 bands. Ground Advantage mixed oz/lb normalized to oz with original 15.999 oz threshold, retains raw cells. Public book scope USPS-PUBLIC, NOT a real warehouse or supplier agreement. Known release hash only; verified effective 2026-10-04 through 2027-01-16 inclusive, next proposed price effective 2027-01-17 per USPS Price Change; later source requires separate verification. Excluded flat-rate/cubic/oversize and fee scope explicitly retained as raw source warnings. Existing import preview/save/duplicate/immutable file hash reused, no schema. Explicit manual Zone 1–9 read-only base reference through existing draft quote API, never actual ZIP quote or eligible ranking. Actual owner original import to disposable SQLite on China Mac exact GitHub 58b0f760: 1 test/22 assertions PASS, independent full-band digest check added thereafter. US Mac quote/preview regression 23 tests/295 assertions/2 skips, no failures. Read-only ERP1 warehouse master lookup: MorePlus us-la and US-NY postal_code null; US-SM Pomona 91767, not usable for MorePlus. No source-derived ZIP chart in the workbook. A1 rate band import implemented; warehouse-origin mapping, surcharge semantics, actual-bill differential and Accounting integration remain gated. No production writes, no ERP2.

## A-USPS-1~4 implementation continuation (2026-11-30)

### Verified source files
- Owner's exact workbook is also downloadable from the official USPS October 2026 price-change resource. The US Mac downloaded the official XLSX to private storage and SHA-256 matched the Owner-provided source: `4674cc49fac54a6193e4f521b11138668a5d66d989aa88edc5a857757fe42645`.
- Only the two requested commercial standard parcel matrices are imported: PM Comm (639 bands) and USPS Ground Advantage Comm (666 bands), 18 zone/service components and 1,305 total bands.
- The parser now includes the source-defined DIM divisor 139, 1-inch upward dimension rounding, whole-pound DIM rounding (Priority: 1 lb; GA: 16 oz), 70 lb DIM cap, Priority and GA nonstandard length/volume fees, and GA oversized-zone prices (combined length/girth >108 through 130 inches).
- Manual/unknown-condition fees remain excluded: package quality/unmanifested, dimension noncompliance, live animal/perishable, nonstandard characteristic, HAZMAT handling/noncompliance. Flat Rate/Cubic products are not represented by these two standard tables.

### Official destination-zone source
- Current USPS PostCalc Zone Chart page: `https://postcalc.usps.com/DomesticZoneChart`.
- Manual service reads the official `GetZoneChart` endpoint once per unique active US warehouse origin ZIP3 for the requested shipping date. Observed current effective date: 2026-11-01 for ZIP3 907, 076 and 917. It also probes the official date window; the current API only confirms mailing dates through 2026-12-30 (10/01/2026–12/30/2026).
- Stores official 3-digit ZIP ranges, the 5-digit general exception sometimes embedded in Column0–3 (e.g. 96700), and 5-digit service exceptions in existing `logistics_rate_zones`; no schema changes and no scheduled/automatic sync.
- Zone resolution: service-specific 5-digit exception first (Priority; Ground Advantage under 16 oz), then generic 5-digit exception, then base 3-digit range. ZIP+4 destination is normalized to its first five digits. Ambiguous/missing zone blocks rather than guessing.
- Each stored zone row carries `review_status=verified` and source provenance `GetZoneChart/{originZIP3}/...`. Quote-time validation checks that the saved chart ZIP3 still matches the warehouse's current origin ZIP3 and blocks dates after the official endpoint's confirmed `valid_until` (currently 2026-12-30) rather than extrapolating.
- Ratebook remains draft: quotes are official published commercial base estimates, not warehouse contract rates; not eligible for allocation ranking, accounting postings, or actual bill settlement until later reviewed/approved.

### Warehouse-origin dependency
- One-time source-backed profile write completed in ERP1 Production through the existing InventoryService (with audit read-back): MorePlus US-LA 90703; XLWMS US-NY 07624; US-SM 91767; Germany DE 31515. US-NY's API timezone `Etc/GMT+11` conflicted with its New Jersey address, so timezone remains blank. US-AMZ has no verified fixed origin ZIP and is deliberately blocked/skipped until its actual dispatch origin is known. Canada WLWY returned only warehouse name/country, no street address or postal code; no address was guessed.
- No recurring warehouse profile sync is introduced. Addresses are one-time maintenance only; future changes remain manual.
- The USPS estimate UI selects an active US warehouse with a saved origin ZIP, service (Priority/Ground Advantage), destination ZIP, measured package weight and dimensions. It explicitly shows the origin ZIP and resolved Zone.

### Verification
- Isolated SQLite regression: 50 tests, 520 assertions, 2 existing conditional skips, zero failures, including the exact official workbook, ZIP3/ZIP5 exception mapping (including a 5-digit exact entry in Column3), two warehouse origins, Ground Advantage under/over 16 oz, DIM rounding, nonstandard fees, oversized pricing, and official zone-chart validity cutoff.
- Frontend `npm run typecheck` and `npm run build` pass.
- No production ratebook import, zone import, warehouse update, release, or ERP2 change is performed by this worktree test run.


## 2026-11-30 continuation: origin confirmation, bill calibration, allocation and accounting reuse

### One-time warehouse-origin completion (ERP1 Production)
- Owner confirmed that Amazon US-AMZ dispatches from the same physical MorePlus origin; no separate Amazon address is to be invented or independently sourced.
- Using the existing InventoryService::updateWarehouse path, the one-time profile write copied the verified US-LA address to US-AMZ and read back the persisted result:
  - us-la / MorePlus: 13767 Freeway Dr., Santa Fe Springs, CA 90703.
  - US-AMZ / Amazon: same 13767 Freeway Dr., Santa Fe Springs, CA 90703.
  - US-NY: 51 Railroad Ave, Closter, NJ 07624.
  - US-SM: 2734 Thompson Creek Rd b, Pomona, CA 91767.
- Production read-back confirmed all four active US warehouses have ZIPs. MorePlus and Amazon share one origin ZIP3 chart fetch (907); the zone rows remain warehouse-scoped. This is a one-time profile maintenance only; no scheduled sync or permanent address rule was added.
- No ratebook or USPS zone rows have yet been imported to Production; those remain after PR merge/deploy.

### MorePlus actual-bill calibration sample
- Library source: 尾程运费匹配结果.xlsx, SHA-256 ac9ba61571bd36fba4ea0f9dffe2f343f6758b5e9b5e295e169927d81f2d4ca1.
- Shipping sheet: 235 bill lines, total USD 3,079.07; 234 USPS Ground Advantage and 1 USPS Priority Mail.
- Matched C-reference bill lines to ERP customer orders and resolved destination ZIPs using the official USPS chart for origin ZIP3 907, effective 2026-10-01. 114 bill lines had a unique Zone (113 unique ERP orders; one order has two bill lines). One destination ZIP 96740 is not covered by a unique chart match and remains unresolved; it is not guessed.
- For the 114 matched Ground Advantage bill lines, calculated published USPS Commercial base postage was USD 1,545.06 versus MorePlus billed USD 1,562.14 (delta +USD 17.08; mean +USD 0.15/line; median +USD 0.38; 96/114 lines within USD 1). The sample supports the official commercial table as a good estimate but does not justify a global percentage/flat correction; keep actual billed cost authoritative.
- Source dimensions do not declare units. The sample was interpreted as centimetres after cross-checking MF414A's ERP packaging record (33.7 × 16.9 × 13.1 cm) against matching bill dimensions. Treat this as a calibration assumption, not a production accounting fact.
- These 114 mapped bill lines currently point to ERP orders that remain pending-shipment or cancelled and do not have matching ERP shipment tracking records. They may validate the published estimate, but must not be posted to Order Profit until shipment identity/status is reconciled. The sole Priority Mail line is not in this matched sample; Priority calibration remains open.
- Existing Production MorePlus batch 1 remains unchanged: bridge preview reported 115 already-applied skips, 109 review rows and 41 excluded rows. No new financial rows were written in this continuation.

### A-USPS-3 / Speeda US-NY actual-cost bridge
- SpeedaUsNyCostBridgeService is now version 2 and supports exact, idempotent application of grouped tracking rows to the existing ShipmentCarrierBilling and ShipmentOverseasHandlingBilling evidence models.
- The bridge refuses to overwrite different existing facts, keeps ambiguous/missing shipment identity in review, excludes KOL source references, records row IDs/hashes/source checksum and audit provenance, and rechecks the plan checksum inside the write transaction.
- WarehouseBillReconciliationService::applyExact now routes both MorePlus and Speeda US-NY through the same exact source/plan preflight and production process gate.
- Actual Speeda evidence reuses the existing CostMaterializationService, AccountingContinuousDeltaCandidateStore and order_cost_entries / Order Profit pipeline; no second ledger or USPS-specific accounting table was added.
- Read-only Production previews across five Speeda US-NY bill batches showed 375 shipping rows: 267 exact-ready, 31 review and 77 excluded. No Speeda bill was applied in Production; ERP_WAREHOUSE_BILL_RECONCILIATION_WEB_APPLY_ENABLED remains a required explicit production gate.

### A-USPS-4 / smart-allocation preview
- AllocationRatePreviewService now reuses the single USPS-PUBLIC ratebook for every active US warehouse while passing the selected real warehouse code to the quote service for origin ZIP and warehouse-specific zone evidence.
- Public USPS quotes now appear in the existing allocation preview as draft_reference, display origin ZIP and Zone, and never add the supplier per-extra-item markup to USPS postage.
- AllocationPlanCostConfirmation consumes the same reference quote as partial_reference; it does not create order_cost_entries or an actual allocation snapshot. Public estimates remain excluded from automatic ranking until the source version is reviewed/approved and bill calibration is sufficiently complete.
- Confirmed warehouse bills remain the authoritative actual cost path into Order Profit.

### Additional verification
- Focused ERP1 regression suite: 58 tests, 668 assertions, 3 existing conditional skips, 0 failures. Includes USPS rate/zone resolution, all four US warehouse origins, allocation-preview public-rate reuse, Speeda exact apply/idempotency, and Speeda actual cost materialization through the existing Order Profit pipeline.
- npm run typecheck, npm run build, workspace-tab build guard, PHP lint and git diff --check pass.
- Packaging MySQL CI previously failed because migrate:rollback --path still selected a newer unrelated migration batch. The packaging workflow now isolates each target migration in its own latest batch before rollback/reapply; this changes only the ephemeral CI test database.
- No Production USPS ratebook import, zone-chart import, Speeda actual-bill apply, ratebook approval, automatic allocation ranking or ERP2 change has been performed.


## 2026-11-30 continuation: formal navigation and logistics 4PX source intake

### Owner-approved navigation
- Added the existing Rate Center as the ninth Logistics level-2 item: 运费测算 → /logistics/rates (logistics.rates), with the existing logistics.view permission.
- Updated both menu/APPROVED_MENU.json and config/erp_shell_navigation.php in lockstep; no new page, route, permission key, or navigation framework was introduced.
- Preserved all existing Logistics child order; the new item follows 物流商.

### Logistics upload access
- Logistics users with the existing logistics.view + logistics.operate permissions can now open the import flow, preview a workbook and save a new version as a draft.
- The separate approval control and approval route still require system.permissions.manage in addition to Logistics permissions. Uploading cannot activate a tariff.
- The public quote / rate-center read permission remains logistics.view.

### 4PX source intake boundary
- Added a safe source-only path for .xls / .xlsx files whose original filename or worksheet name identifies 4PX but whose worksheet layout is not yet mapped.
- Such a file is retained privately with its SHA-256 fingerprint, original filename, sheet inventory and uploader; the Rate Center records a 4PX 待解析原始费率文件 draft.
- The UI explicitly reports that no rate rows were parsed. Source-only drafts contain zero rate components, bands and zones, have no verified effective date, cannot be approved through the current Germany-only approval flow, cannot be quoted, cannot enter allocation ranking and cannot write Order Profit.
- This deliberately avoids guessing 4PX's column layout, zones, dimensional divisor, weight rounding, surcharges, remote-area rules, currency or effective date. Once Logistics uploads the first real 4PX workbook, inspect the exact original and implement a source-specific parser only for fields the file actually supports.
- Unknown .xls / .xlsx files are also retained as non-quotable 待识别 source-only drafts rather than silently discarded.

### Verification to complete
- Run focused menu baseline, App Shell navigation, Logistics Rate Center workflow, 4PX source-only intake, parser and architecture hash tests.
- Run TypeScript typecheck and production build including the mandatory workspace-tab verifier.
- Prepare an isolated Local/UAT browser view for Owner inspection. No production menu change or rate upload is applied until this package passes Owner UAT and the separate Production release gate.


### CI scope and known baseline drift
- Extended the existing ERP1 Logistics Rate Center workflow path filters and SQLite job to run the navigation and domestic-logistics closure regressions alongside the Rate Center tests.
- Focused acceptance passed: 59 tests / 1,204 assertions (2 existing conditional skips), plus the new approved-menu item test (1 test / 5 assertions).
- TypeScript typecheck, production build, workspace-tab build guard, PHP lint and route registration passed.
- A separate broad governance-test invocation also exposed pre-existing repository baseline drift outside this change: the global approved-menu runtime snapshot differs in other modules (e.g. existing Marketing/Inventory/Procurement entries and the carrier label), while the architecture frozen directory/file allowlists no longer match current main. The new logistics menu item-specific baseline, App Shell tests, domestic logistics closure and Rate Center tests pass. This task does not silently rewrite unrelated Owner-approved menus or frozen architecture inventories.

### 2026-12-01 integration with merged module RBAC (#998)
Preserve the main branch's existing logistics.rates.import or system.permissions.manage requirement in addition to logistics.view and logistics.operate. The module.logistics grant expands to the draft import permission; scoped approval remains administrator-only. No change to role assignments or database schema in this PR. Retest the module grant, restricted operator denial, source-only upload and navigation on the integrated head.

## 2026-12-01 A-SD continuation — domestic reference calculation

- Scope: ERP1 only. Reuse Rate Center, versioned quote engine and existing allocation preview. Source version 3 in production is the 2026-11-23 SD supplier workbook (not a separately verified 4PX tariff). Source has 389 components, 875 bands, 28,332 postal evidence rows. No production row changes or duplicate upload.
- Existing base rules: linear weight band (fixed parcel charge + billed kg times unit charge), max actual/dimensional basis, per-country minimum and rounding; 176 components carry a max basis, 213 review_required before this change.
- Exact archived source identity only, draft-only: bind standard AU four-zone and economy AU three-zone evidence separately; preserve leading zeroes, reject excluded/ambiguous/missing postal evidence; match PH Manila/other and MY East/West labels for the two standard services. Default grams and divisor 8000 come from those specific sheets. No new approval or automatic dispatch eligibility.
- KR standard channels: known excluded postal rows block; exact five-digit remote evidence applies the stated per-parcel surcharge. The legacy alternate postal format is not assumed equivalent. Special US/CA: strict minimum dimensions and length; US sum limit / CA girth limit; stated girth fee. All still partial transport references, not a determination of legal or carrier eligibility. Explicit existing catalog restrictions remain blocked.
- Rate Center now offers Chinese SD service choices, destination, parcel dimensions, fixed vs weight fee and surcharge detail. Existing allocation comparison retains its warehouse summary and exposes all domestic service price references separately from route selection. No order, inventory, cost snapshot, historical bill or accounting write.
- Exact original workbook regression: 1 test / 58 assertions, pass. Synthetic comparison and source-identity/zone-scope guard: 1 test / 17 assertions, pass.
- Open: SDZH Europe tax-inclusive product rules (including tax/declared-value inputs), SD-S small (dimensions, weight basis, restrictions), full postal evidence for other countries and address types, restrictions by actual cargo, supplier confirmation of unresolved fee rules, taxes/duties and additional costs, actual domestic bill reconciliation and apples-to-apples complete overseas landed/dispatch cost. No automatic ranking or live tariff approval.

## 2026-12-01 A-SD-2–5 continuation

- Source 1123, same immutable file identity; no production rate data rewrite. SDZH three channels: max actual/DIM 8000, unrounded reference only (rounding not specified), rectangular size bounds, Spain/Portugal prefix exclusions and Romania 42 CNY/parcel surcharge. Original prices include customs duty but exclude VAT. B57–60: optional truthful declaration EUR/USD, reject stated inclusive limits, separate confirmed IOSS carrier collection zero or manually supplied verified VAT rate plus two percentage points. No statutory VAT rate table included in the file. Tax scenario is not a complete quote or sales VAT calculation.
- SD-S: explicit gram increment, rectangular size/strict weight limits, stated declaration limits in original currencies and DDU recipient tax responsibility. Weight-basis assumption is actual-only scenario; source does not specify DIM. Explicit listed catalog restrictions stay blocked. Other exact postal evidence still requires supplier scope confirmation; no assumed default service for missing postcode.
- Existing allocation snapshots preserve factory deferred routing. When explicit carrier/service is present, select exact SD service; otherwise use existing default reference only when both fields are blank. Unknown spelling/alternate service is not silently aliased. Actual domestic shipments observed in ERP use carrier 4PX with SD services; quote source SPEEDA is separate.
- Existing CarrierBillingImportService gets an opt-in speeda_sd provider preflight: FACTORY shipment, known SD service, unique tracking, CNY, bill reference and billed date; incomplete tracking groups held for review, conflicting existing evidence never overwritten. Read-only comparison to exact single submitted/confirmed native-currency snapshot, no split guesses. Unclassified difference remains ineligible for calibration until equal fee coverage is proven. Existing gated apply and Accounting source precedence retained.
- Production read-only evidence: 144 shipment carrier billing records (27 Tianyun EUR, 115 MorePlus USD, 2 AfterShip without currency); only one carrier bill import batch (Tianyun). No actual domestic SD settlement bill, so no real sample correction, no new ledger rows or adjustment coefficients. Need actual settlement original, tracking, carrier/service, billed weight, charge components, currency and bill date; compare like-for-like and verify tax/handling/inbound costs before ranking.
- Real 1123 isolated test 1/78 PASS, SD billing synthetic test 1/14 PASS, existing allocation/carrier-billing regressions PASS after preserving deferred routing. Production UAT and CI remain mandatory.
