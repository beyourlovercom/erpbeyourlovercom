# ERP Historical Logistics Archive V1

## Contract
- Two independent evidence tables. The archive is not an order, shipment, inventory, finance, or carrier dispatch ledger.
- Source file SHA-256, row number, raw eight permitted logistics fields, evidence hash, match classification, batch state and actor/time are preserved. Alternative source evidence is explicitly review-only.
- Exact unique order identity plus exact unique tracking identity may link to an existing visible order; no fuzzy match, no generated orders, no auto-dispatch or tracking synchronization. Missing year is not inferred. An exact order+tracking pair in the separately verified KOL history can link to a single active KOL, or inherit an active canonical order’s explicitly assigned KOL (child inherits parent); disagreeing identities are quarantined, and supplemental sources never link. Historical evidence remains independent of official orders and fulfillment.
- Internal authorized staff can search full or partial order/tracking identifiers; full email lookup is limited to an independently verified linked order or KOL and inherits canonical order/KOL permissions. Raw input email/address fields are never persisted. Staff can search from `/logistics/historical-archive` and `/orders`; unmatched archives remain separate from the official order list and totals. External/KOL-only scopes cannot view this evidence.
- Both write flags default to false. Preview and commit are explicit separate operations. Commit revalidates a manifest against current order identities and refuses drift. A committed batch can be rolled back without removing its evidence; schema rollback refuses populated tables.

## Release gates
1. Confirm new main and rebase this isolated work without overwriting concurrent code. Run targeted Laravel/Vue tests, typecheck, build, existing release procedure and CI.
2. Back up the production database and release. Apply additive migrations only with approval, confirm both flags false, check authorized read-only archive and order search, verify existing order/shipments endpoints and normal operations.
3. With separate import approval, verify input hashes and preserve originals privately. Enable preview narrowly for the authorized operator, review actual production counts and classifications independently. Import the primary and alternative evidence files separately, in their correct modes. Do not publish private spreadsheets to Git.
4. Commit only after the exact manifest is reviewed. Reconcile archive rows, both search surfaces and operational ledger invariants. Disable both write flags after acceptance.
5. Rollback: authorized batch-state rollback or code rollback, retaining evidence tables and backup. Never drop populated evidence or restore an old full production DB over newer operations.

## Test evidence
- SQLite broad regression: 61 tests / 1326 assertions; Vue targeted 12 tests; typecheck and production build including 30-tab workspace verification passed.
- Actual private source replay in isolated SQLite: 6186 evidence rows (5848 primary, 4 alternative, 334 historical), 28 duplicate raw evidence rows, 2387 carrier values; preview/commit/idempotent replay and non-destructive rollback passed, operational counts unchanged. Private source files and receipts are excluded from Git.
- Read-only production classification identified 754 uniquely linked existing orders, and candidate KOL links for 934 evidence rows; source alternatives are isolated. Production schema migration/import remains gated and all identities need live revalidation before commit.
- Existing broad frozen ModuleArchitectureTest had three fixed-set baseline failures on unmodified old main; baseline tests were not weakened. Isolated MySQL8 CI is required for this PR. Production MySQL acceptance remains pending.
