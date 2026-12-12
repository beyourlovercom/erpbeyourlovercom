# ERP1 库存预警设置 V1.1 — R4 evidence

- Isolated US Mac mini worktree, synthetic SQLite, local-only Chrome, no production writes. Base 0dcc7e2b; subsequent main synchronization before PR. R0 visual proposal accepted by Owner instruction to execute R0–R5.
- R1–R3 implemented: scope singleton, audited and versioned save, warehouse and product selection, tag filtering, per-warehouse exclusions, pause/restore and old snapshot preservation; existing warehouse management plus inventory view permission. No new roles. Existing V1 forecast rules unchanged.
- R4 local PHP regression 36/36, 514 assertions PASS; original V1 Chrome regression PASS; V1.1 browser scope, preview, confirm, pause, default restore, bulk operations, tag filter, mobile, restricted access PASS. Two actual synthetic UI captures plus protected separate guide. V1 guide unchanged. Typecheck/build/30-tab protection verified. Test account permission fixture added only in isolated test; fresh contexts for role switching.
- New CI coverage in existing SCM Restock workflow. Production release not claimed; final exact-head CI and Owner live UAT/release gate remain mandatory.
