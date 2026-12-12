# ERP1 Restock Gap V1 — R5 evidence

- 2026-12-11, US Mac mini, isolated loopback Chrome / SQLite disposable data, no production mutations. Latest main 22e0b26d merged without conflict.
- R5.2: confirmation, following, refresh without repeated unread notice, ETA +2 then +1 day reopening, healthy and resolved tabs, 390px mobile drawer, read-only role PASS. Original DOM timeout was a test locator mismatch with current AG Grid, fixed by using actual SKU cell and row index.
- R5.4: column visibility persisted across reload, defaults restore, maximize, page size and search PASS. Four browser screenshots from synthetic fixture committed to public/assets/guides/restock-gap-v1; canonical Markdown manual and preview-first idempotent audited import with overwrite protection. Contextual guide permission inventory.view; automated HTTP and import checks PASS.
- Local PHP regression: 30 tests / 405 assertions PASS. Includes inventory forecast/decision/workflow, independent supply regression and Guides.
- R5.3 previous production read-only estimate: 5 warehouses, 113 candidates, 20 initial cases, 17 unknown stock, 4 recipients (estimated 80 individual records), 1.382s. No notifications sent. Initial ETA not recorded; verify actual first scan before enabling.
- R6 remains: exact-head CI, release authorization, backup, deploy/migration, deliberate enablement and first-scan check, import manual with authorized actor, production read-back. Owner live UAT not claimed. Feature gate remains disabled by default.
