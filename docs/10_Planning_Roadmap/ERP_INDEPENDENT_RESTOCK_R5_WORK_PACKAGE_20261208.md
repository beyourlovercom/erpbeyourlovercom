# ERP Independent Restock R5 — PI / PL Export, 2026-12-08
OWNER_AUTHORIZATION: 2026-12-08 "pass，按照建议执行下一步" following approved R1–R4 then R5 roadmap.
WORK_PACKAGE_ID: ERP-INDEPENDENT-RESTOCK-R5-20261208
BRANCH: feat/erp1-independent-restock-r5-20261208
WORKTREE: /Users/a/AI/worktrees/erp1-independent-restock-r5-20261208
BASELINE: b2855b163ddd0e246013bc55a63d62f8a8b95e12 (parent #1078)
DEPENDENCIES: #1078 R1–R4 exact revision b2855b16 (stacked, not merged).
DEPENDENCY_TYPE: STACKED_PR
DEPENDENCY_STATUS: parent automation verified; merge/UAT pending.
PARALLEL_SAFE: YES only within this isolated worktree; no other writes.
FOUNDATION_CHANGE_REQUIRED: NO
MENU_IMPACT: NO; retain existing independent restock page.
EXECUTION_PROVIDER: GPT+DC in dedicated worktree.
VERIFICATION_TIER: HIGH_RISK
OWNER_VISUAL_EVIDENCE: existing approved two-download-version mockup; user authorized R5. Live Owner UAT remains pending under R8.
SCOPE: Generate a separate XLSX per saved V1/V2 from immutable snapshot. Two worksheets PI and PL-美国仓 (US; PL for other country). Latest actual source "模板-PI PL美国moreplus仓.xlsx", SHA256 07b8a15ff37953d26ee73ddb7079d5fff4044ee5173cb4ffb7665588ac1bba8f. PI header row 4 A:I Item/SKU/代码/Description/QTY/每箱个数/箱数/单个产品包装尺寸/单个产品毛重. PL header row 4 A:K Carton# 箱号/SKU/Description 品名/Boxes 箱数/Qua 每箱数量/QTY 整体数量/G.W 毛重KG/长CM/宽CM/高CM/体积CBM. Reconstruct only these two worksheets; avoid copying historical rows or unrelated template tabs. Dynamic rows and correct totals; no 18 SKU cap. For mixed carton emit same carton no grouped with one counted box and weight/size once, total SKU quantities per row. Missing metadata stays truly blank. Unknown packing is an unassigned quantity row with blank box number/count/pack/weight/size. Never use uncertain 588 etc as CM. V1 known carton counts may auto-generate only when no explicit cartons supplied, with quantity bound; V2 actual cartons from employee input, never forced rounding. Frozen optional metadata: verified warehouse mapping or canonical fallback, product description, explicit or unique verified approved factory code, approved packaging dimensions/weight, warehouse destination fields. No live master lookup during download. Missing fields for old snapshots remain blank. No label worker required. Signed-in users with logistics.view may download their accessible restock version; no unversioned draft download; download is read-only and does not change stock. No file upload, OCR, approval, role changes, SCM linkage, or forecast deduction. No production changes.
ACCEPTANCE: source template columns and formulas verified; V1 468/28, V2 different actual and prior bytes content unchanged; 4 SKU mixed carton count once; missing metadata blank, unknown packing rows, no formula injection, >18 lines, valid XLSX reader roundtrip, permission negative and read-only; existing R1-R4 tests and typecheck. R5 candidate not owner UAT; R6–R8 excluded.
GIT_DELIVERY: one dependent draft PR against parent R1–R4 branch. Do not merge or deploy; rebase after parent merge if needed.
PACKAGE_STATUS: implementation authorized, candidate.
CURRENT_TRACK_PHASE_MAP: R1–R4 verified automation parent; R5 export; R6 SCM binding; R7 supply deduction; R8 UAT/release.
ESTIMATED_EFFECTIVE_HOURS: 2h planning; actual unknown, no inferred actual effort.
PROGRAM_REMAINING: UNKNOWN WITH EVIDENCE; current track remaining R5–R8 planning 8h. Historical global program references unchanged.
