# ERP Independent Restock R1–R4 — 2026-12-07
OWNER_AUTHORIZATION: Explicit "推进执行 R1-R4".
EXECUTION_PROVIDER: US_CODEX_CLI
VERIFICATION_TIER: HIGH_RISK
BASELINE: 2687d75e9115487d64538630e8170270b665bce9
WORKTREE: /Users/a/AI/worktrees/erp1-independent-restock-r1-r4-20261207
SCOPE: R1 independent list/create/edit; R2 SKU add/remove, quantities and rounding; R3 cartons including mixed and partial; R4 immutable initial and final version snapshots. No new L1/L2 menu: use page-level link from existing SCM restock page. No alteration to old plans, stock, recommendation, SCM tracking, labels, or legacy PI.
DATA CONTRACT: additive migration for independent restock orders (id, unique reference, warehouse_id FK, transport_mode nullable sea/air/other, status draft/arranged/final, current_revision unsigned integer, draft_payload JSON, created_by/updated_by nullable user references, timestamps), and immutable independent restock versions (order_id FK, version 1 or 2 unique per order, payload JSON, actor nullable, created_at). Use existing models/permissions/audit conventions. Payload is a historical document snapshot only, not stock truth. Product lines: canonical product_id, SKU snapshot, requested_qty nonnegative integer, units_per_carton nullable positive integer, rounding up/down/exact, calculated actual_qty. Missing pack size leaves requested qty unchanged and carton count unknown, no blocking. Resolve actual product identity server-side. Optional codes/weight/dimensions nullable; no invented zero. Cartons: stable sequential positive carton_no, lines with product_id and positive qty; each physical box counted once even mixed; optional positive weight kg and dimensions cm. Generate full cartons for known up/down, exact leaves remainder/partial, manual add/edit/delete carton and mixed lines. Draft mismatch permitted, final snapshot requires SKU quantity reconciliation where explicit cartons exist; unknown packing stays blank and warning, not blocking merely missing optional data. V1 freeze once when user confirms arrangement, V2 edits copied from V1 but actual quantities can be edited directly without forced rounding; final snapshot immutable, replaces planned supply logically in future R6/R7 only. No overwrite of V1. Draft saves and transitions guarded by transaction lock/revision check and existing inventory/logistics authorization; no direct production writes. Existing audit mechanism for mutations. List server pagination. UI existing form and page action standard. V1/V2 export buttons not functional until R5; do not present false download.
ACCEPTANCE: 200/12 up=204/17; 100/24 up=120/5; 150/24 down=144/6; total 468/28. Mixed 1 carton with 4 SKUs counts once, exact remainder, missing pack/code/weight supported. Authorization negatives, draft isolation, immutable V1/V2, stale revision, final exact data, no stock writes. Add targeted PHPUnit/Vitest tests, lint/typecheck if available. No production config/secrets/database use; test SQLite or isolated fixtures only. Do not copy production .env.
OUT_OF_SCOPE: R5 Excel generation/download, R6 SCM binding, R7 supply deduction, R8 release/UAT; no paper upload, OCR, approval, special factory roles, extra features. Do not merge or deploy. Do not run live provider calls. No changes in other worktrees.
DELIVERY: code/tests in dedicated worktree; report exact changed files and raw test results; commit/push draft PR only after verification and via existing authorized workflow; no merge.
ESTIMATE: R1–R4 planning 7.5h, actual unknown; no downstream estimate change.

WORK_PACKAGE_ID: ERP-INDEPENDENT-RESTOCK-R1-R4-20261207
BRANCH: feat/erp1-independent-restock-r1-r4-20261207
AGENT_SESSION: US Codex (dedicated worktree; previous session ended without edits)
EXPECTED_FILE_SCOPE: new independent restock module, additive migrations and manifest, new Vue pages, bounded existing SCM restock page link and routes, targeted tests and this package.
DEPENDENCIES: NONE; existing product/warehouse/authorization/audit contracts already in main.
DEPENDENCY_TYPE: NONE
DEPENDENCY_STATUS: SATISFIED at verified baseline 2687d75e; no stacked PR.
PARALLEL_SAFE: YES for new isolated code; inspect route/link and migration overlaps before integration; no shared foundation edits.
FOUNDATION_CHANGE_REQUIRED: NO
MENU_IMPACT: NO; preserve approved SCM restock menu and use an internal page link.
APPROVED_MENU_CHECK: PASS (no governed menu change).
OWNER_VISUAL_EVIDENCE: GPT provided rendered interactive independent-order and mixed-carton proposals, then the simplified two-version workflow and three action mockup. Owner corrected the paper-work boundary and explicitly directed "推进执行 R1-R4" after the corrected proposal. This authorizes the agreed functional scope and existing UI mockup implementation; no claim of live UAT PASS.
OWNER_UAT: PENDING, live review later under R8.
GIT_DELIVERY: one branch/one Draft PR; no merge or deployment in this work package. No production DB migration. Do not edit global governance.

## PROJECT POSITION
PROGRAM_ROADMAP: Architecture/Foundation complete → Inquiry M1.0/M1.1 → Order Fulfillment → Product/SKU → Order Create/Edit → Inventory Foundation/Batch Sync → Manual Fulfillment → Woo inbound → Tracking outbound → Sync orchestration → KOL Foundation/CRM/Collaboration/Bridge/Content/Finance/closure → Inventory Reservation/Fulfillment Intelligence → Accounting/Procurement → remaining Inquiry → Milestone release → Product/Media/Content/SEO/Shopify → Production hardening. Historical order per document 13; current operational priority per document 28 and Owner selection.
CURRENT_TRACK_PHASE_MAP: R1 independent list and creation; R2 quantity rounding; R3 cartons; R4 two versions; R5 PI/PL; R6 SCM binding; R7 supply deduction; R8 CI/UAT/release.
COMPLETED_PHASES: None in this package; existing SCM V4.1 and legacy restock remain unchanged.
CURRENT_PHASE: R1–R4
CURRENT_WORK_PACKAGE: ERP-INDEPENDENT-RESTOCK-R1-R4-20261207
PACKAGE_STATUS: OWNER_AUTHORIZED / implementation pending
WAITING_PHASES: R5–R8
BASELINE: origin/main@2687d75e9115487d64538630e8170270b665bce9
GITHUB_STATE: Dedicated branch created from main; Draft PR to contain contract and code.
SOURCE_CONFLICTS: AI/CURRENT_CONTEXT.md historical Aug 29 prioritizes KOL; current main PR #1075 and Sept 19 roadmap document 28 reconcile operational progress; Owner explicitly selected this bounded warehouse scope. Do not revise old program docs here.
GLOBAL_GATE: Architecture complete; scoped verification and Owner live UAT pending.
PRODUCTION_DEPLOYMENT_STATUS: NO for this package; no runtime changes.
NEXT_DEPENDENCY: R1–R4 code/test verification and then R5 after scope approval.
EVIDENCE_AS_OF: 2026-12-07.

## ROADMAP HOURS
CURRENT_PACKAGE_ESTIMATE: 7.5h planning, range 6–10h.
KNOWN_CURRENT_TRACK_REMAINING: 15.5h total planning R1–R8 at activation; R5–R8 8h planning.
ARCHITECTURE_GATE_REMAINING: 0h, document 13 complete.
MVP1_TOTAL_ESTIMATE: 122–190h historical total.
MVP1_PLANNING_BASELINE: 166h historical planning.
MVP1_MAXIMUM_ENVELOPE: 192h historical maximum.
MVP1_REMAINING: UNKNOWN WITH EVIDENCE; document 13 incomplete ledger and overlap map.
POST_MVP_KNOWN_INCREMENT: 68–120h historical Woo inbound/single outbound, not this package.
LONG_TERM_CUMULATIVE_RANGE: 235–402h architecture; 603–1018h automated operations; 1059–1802h growth; 1595–2714h full core; 1819–3146h all expansion, historical cumulative horizons, never summed.
PROGRAM_REMAINING: UNKNOWN WITH EVIDENCE; document 13 lacks accepted actual ledger and overlap map.
COMPLETED_ACTUAL_EFFECTIVE_HOURS: UNKNOWN WITH EVIDENCE; no accepted work log for this package.
ESTIMATE_CONFIDENCE: MEDIUM.
ESTIMATE_AS_OF: 2026-12-07.
ESTIMATE_METHOD: Bounded existing module reuse and implementation/testing planning; not elapsed time.

## ESTIMATED CODEX HOURS
PREFLIGHT_AND_SCOPE: 0.5h (0.5–1h).
CORE_EXECUTION: 5h (4–6h).
TEST_AND_VALIDATION: 1.5h (1–2h).
REMEDIATION_BUFFER: 0.5h (0.5–1h).
ESTIMATED_EFFECTIVE_HOURS: 7.5h.
ESTIMATE_RANGE: 6–10h.
ESTIMATE_BASIS: R1 2h, R2 1.5h, R3 2.5h, R4 1.5h; total 7.5h.
OWNER_REVIEW: EXCLUDED
MERGE: EXCLUDED
MIGRATION: INCLUDED
MIGRATION_FILE_AUTHORING: INCLUDED
MIGRATION_EXECUTION: EXCLUDED
UAT: EXCLUDED
DEPLOYMENT: EXCLUDED
