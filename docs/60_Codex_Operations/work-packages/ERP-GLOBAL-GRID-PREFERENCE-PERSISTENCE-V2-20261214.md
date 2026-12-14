# ERP — Global Grid Preference Persistence V2.0

## Owner acceptance contract
- All account-scoped GlobalGrid/OmsGrid pages keep personal visibility, order, widths, density and stable ordered left/right field IDs.
- Every newly introduced optional field is unchecked by default. Existing initial defaults remain compatible; a new technical mandatory column requires explicit approval.
- Never evict or reorder either fixed region because of a release, data refresh, newly added field, narrow viewport, or browser cache. Explicit user pin edits are the only normal way to change the corresponding fixed region. General default reset preserves fixed IDs.
- Never clear personal preference records in an upgrade. Account revision is authoritative; stale devices and legacy tabs must not overwrite migrated layouts.

## Read-only production baseline (2026-12-14)
Active release: erp-dealer-lingxing-pr1180-55b44e21-20261214.
176 grid.* records, 11 accounts, 99 namespaces; 170 old OMS-style fixed-count layouts, zero fixed-ID layouts, six other preference shapes.
Legacy V1 stored counts, not actual pin IDs. Derive proposed IDs from stored V1 column order and the matching deployed page's domain-lock rules. If the true prior identity cannot be determined, block automatic migration of that record and obtain a verified baseline; do not silently substitute new fields. No production rows were changed during this audit.

## Candidate implementation
Account GET/PUT with account-and-namespace revision, transactional compare-and-swap, downgrade rejection, persistent scoped pending edits and bounded retries. Additive migration on successful legacy read preserves the raw stored columns; fixed IDs, direction, order and unavailable fixed-ID reservations survive restoration. Existing layout hides unknown optional fields; future definitions must also follow the AGENTS.md default-hidden contract for first-login/default-reset paths.

## Required release gates (not yet passed)
1. Record a protected read-only inventory/export of all 176 existing preferences. Compare V1 and V2 rendered fixed identities/order for all 170 applicable records, using the deployed definition/alias/lock contract; explicitly handle any ambiguous or unavailable legacy IDs. Verify the six other preference shapes stay unchanged. Do not write to production during preflight.
2. Run full CI and actual browser checks (Liang product master, other account, domestic/overseas/order/inventory and V2 field dialog); include new fields, refresh/relogin, second browser, network interruption, conflicting tabs, explicit left/right changes, narrow viewport, restore default, permission/schema changes.
3. Enforce the future optional-field default-hidden contract for first-login and default-reset paths; no regression from existing visible fields. Add a release-level schema/default compatibility guard; do not claim all future schema changes are mechanically prevented by this draft.
4. Only after explicit release approval: preserve rollback evidence, deploy backend/frontend together, verify existing preference hashes/identity invariants and account-scoped readbacks. No bulk reset or loss of user settings. Rollback must not allow older clients to discard fixed IDs; preserve migrated records and verify compatible fallback.

## Local evidence
78 frontend tests across 11 files passed; backend UserUiPreferenceTest 6 tests / 54 assertions passed using isolated in-memory SQLite. Production database was queried read-only. Final CI, real browser UAT, and historical per-record migration preflight remain required.

## R5–R7 continuation (2026-12-14, latest production baseline)
- Main and production advanced to d8df5bc5 / erp-api-unlock-pr1179-092606ad-20261214; the candidate incorporated main via 65fb5787. Previous CI 7/7 applied to the prior head only.
- Read-only protected export: 177 rows / 11 accounts / 99 namespaces; 171 V1 OMS records plus six native-format records. All 171 pass raw structure checks (unique column IDs, valid pin counts with a remaining center). Baseline SHA256 45a290e63b4b8fb919d31b8660cba817666a330afe5cebe320a26e9b02636535; local audit only, no employee data committed.
- Static lock variant comparison: 168 initially consistent candidates, three allocation records dependent on registry lock behavior. Production config and read-only empty-order registry projections verified enabled registry and nonempty catalog for all five allocation accounts, explaining the three variants (order_number lock disabled by registry). This is not a per-user rendered layout proof.
- Candidate now blocks automatic migration when raw visible IDs are missing, aliases collide, or current V1 rules disagree with the saved pin identities. Ambiguous records retain original DB payload; no forced replacement. Persist new optional default-hidden identities through reset/reload and protect fixed widths in both settings dialogs.
- Real Chrome isolated SQLite: product/inventory/procurement canary, inventory matrix, and product V1-to-V2 migration with exact left/right pins, 69-code checkbox, missing optional brand, narrower viewport, clearing local cache and fresh browser session all passed (3 tests). The original test had stale product-name, V1 dialog, and AG Grid pinned DOM selectors; updated only to current contracts. This evidence was collected before final default-hidden/backend downgrade hardening.
- Latest focused regression: 83 frontend tests, prior backend 6/6; rerun exact head and CI before merge.
- No production configuration records changed. R5 remains gated on full current-schema/permission-rendered verification of all 171 (not just static raw order), and R6 on exact-head browser/CI and future/new-account field definition guard. Do not mark the draft ready or publish until these are resolved; keep rollback compatibility protection for fixed IDs.
