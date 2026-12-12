# ERP1 库存预警设置 V1.1 — R4 evidence

- Isolated US Mac mini worktree, synthetic SQLite, local-only Chrome, no production writes. Base 0dcc7e2b; subsequent main synchronization before PR. R0 visual proposal accepted by Owner instruction to execute R0–R5.
- R1–R3 implemented: scope singleton, audited and versioned save, warehouse and product selection, tag filtering, per-warehouse exclusions, pause/restore and old snapshot preservation; existing warehouse management plus inventory view permission. No new roles. Existing V1 forecast rules unchanged.
- R4 local PHP regression 36/36, 514 assertions PASS; original V1 Chrome regression PASS; V1.1 browser scope, preview, confirm, pause, default restore, bulk operations, tag filter, mobile, restricted access PASS. Two actual synthetic UI captures plus protected separate guide. V1 guide unchanged. Typecheck/build/30-tab protection verified. Test account permission fixture added only in isolated test; fresh contexts for role switching.
- New CI coverage in existing SCM Restock workflow. Production release not claimed; final exact-head CI and Owner live UAT/release gate remain mandatory.

## Owner addition — China factory
- Include active FACTORY in supported warehouse scope and default all. Reuse FactoryDemandForecast paid 90-day sales / two-month demand and manual override. Only known factory SKU availability; held native stock is unknown; no overseas inbound batches credited to factory. Existing 007, US-AMZ and TINGON remain outside scope.
- Production read-only prior factory metric: 30 eligible inventory rows, 3 held, 23 positive demand among verified rows, 4 below threshold, no manual override. This is a pre-release estimate; no production writes or notifications.
- Combined isolated PHP 40 tests / 616 assertions PASS; factory-specific paid sales/manual threshold, held stock, pause/resume, acceptance and resolution. Settings Chrome PASS with factory checkbox, manual demand detail and all original interaction checks; regenerated guide screenshots. Build and 30-tab gate PASS.
