# ERP Help Center V1.0 — R3–R5 isolated delivery (2026-12-10)

## Scope and evidence
- Main baseline 0e4c84ea; merged into the existing #1119 candidate. R1–R2 old head be3097b1 had eight successful GitHub workflows.
- 44 new manuals plus restored illustrated restock manual = 45 total, ten categories. 44 actual Chrome page screenshots plus 11 previously accepted restock captures, and one existing finance workflow SVG = 56 image references verified loaded.
- Actual business pages: 44/44 authenticated read-only captures, with the KOL approval page verified using the dedicated synthetic manager account after the ordinary admin got HTTP 403. No production RBAC changed.
- All 45 guide articles imported/published in disposable synthetic SQLite through existing Guides service; 45/45 browser render and image checks; directory 10 categories, search, category filtering, no-result behavior and mobile width check passed.
- Build, vue-tsc typecheck and Guides Vue tests passed. Reuse existing finance billing manual, not a second billing engine. Catalog and PNG hashes in resources/content/manuals/help-center-capture-manifest.json.
- Important limit: 44 new articles are first-edition practical page guides with one real screenshot each (billing also has existing flow illustration). Their business actions are documented based on page controls and existing implementation; no end-to-end live dispatch, external API, financial settlement, inventory or account write was performed. Some synthetic logistics queues were empty. Restock retains its independently tested 11-step workflow.
- Isolated US Mac worktree used instead of 007windows due to earlier source transfer failure. No production environment modifications. The existing architecture baseline discrepancies remain outside scope. R6–R7 production batch import with duplicate/draft/edit safeguards, contextual links, CI and production readback remain separate.

## Reproduction
Use an isolated development worktree without production .env; npm run build; set BYL_GUIDE_CAPTURE_DIR to an absolute evidence directory.
- node tests/e2e/support/run-help-center-batch-capture.mjs
- node tests/e2e/support/run-help-center-batch-manuals.mjs
The second script publishes only into a disposable test DB and deletes the test environment on completion; it is not a production importer.

## R6–R7 handoff
Implement controlled batch import on existing Guides service using the versioned catalog, exact canonical slug, preview-only default, active guides.manage actor, duplicate detection, no overwrite or republication of drafts, image manifest checks, audit, and explicit release approval. Decide whether to deepen high-frequency fulfillment manuals with populated fixtures and action-level screenshots before formal publication. Keep the 44 existing captures and add only necessary missing detail.
