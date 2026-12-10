# ERP Help Center V1.0 — R1–R2 acceptance

Owner-approved scope: #1118 / #1119, recovery of #1094 on ERP1 Restock V2.3 baseline. Reuse Guides; no production database, order or warehouse writes; no new migration, no independent knowledge base.

## Acceptance and evidence
- Candidate baseline f31b4c8e on main 871fc4fc; initial seven GitHub checks passed. 007windows full download timed out; use isolated US Mac development worktree, not the live release, with disposable synthetic SQLite and loopback-only browser traffic.
- Chrome capture: 11 versioned PNG files under public/assets/guides/restock-v1-v2. V1 492, V2 444, shortage 48; real isolated UI workflow including V1 revisions, Excel download, AI correction, carton edits, reconciliation and SCM linkage. Screenshots contain synthetic UAT records, not customers or live orders.
- New content import and directory smoke: dry run / apply / repeat; one canonical guide, all 11 images loaded, category filtering, full-text-only search, no-results recovery, both contextual links open new tab, 390px mobile with no document overflow, no JS errors.
- Existing Guides RBAC and audit service are preserved. No automated overwrites, automatic republishing of drafts, alternate-slug duplicates or implicit production writes.
- Full architecture frozen inventories remain historically out of sync: same three failing cases reproduced on unmodified f31b4c8e. No baseline reset, unrelated migration or broad refactoring in this work.

## Reproduce in a disposable development worktree

Build with npm run build. Do not copy production .env. Use the existing test fixture helper.
- php vendor/bin/phpunit tests/Feature/Guides/GuidesKnowledgeBaseTest.php
- npm run typecheck
- npx vitest run resources/js/Pages/Guides/Index.test.ts resources/js/Pages/Guides/Show.test.ts
- BYL_GUIDE_CAPTURE_DIR=/absolute/isolated/evidence node tests/e2e/support/run-help-center-r1r2-browser.mjs
- BYL_GUIDE_CAPTURE_DIR=/absolute/isolated/restock-capture node tests/e2e/support/run-help-center-restock-v23-capture.mjs

## Controlled production release gate (NOT executed in R1–R2)
Deploy the approved candidate only after current CI and owner release authorization. Confirm backup and production version, select an existing active user who has guides.manage; no role grants or user creation.
1. php artisan guides:import-restock-manual --actor-id=<authorized-user-id>
2. Only if the preview succeeds, with explicit release approval: php artisan guides:import-restock-manual --actor-id=<authorized-user-id> --apply
3. Repeat preview; verify UNCHANGED/no duplicate, audit evidence, exactly one published canonical slug, all 11 image requests, both context links and staff permission isolation.
4. Any conflicting existing content, draft or duplicate: stop and review; no silent updates or republishing. Do not close #1094 until the approved production readback. Future version updates use controlled content reconciliation, not overwrite-by-default.
