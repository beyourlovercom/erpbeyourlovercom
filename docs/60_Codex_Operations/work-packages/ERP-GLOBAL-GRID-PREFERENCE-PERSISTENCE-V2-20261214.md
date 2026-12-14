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

## Final R5 evidence, 2026-12-14 (before production release)
- GitHub CI: 10/10 successful on 8723091a against main 721d2906; a later R5 runtime guard and parallel PR #1188 require exact-head revalidation.
- Fresh production preference export: 177 rows, 11 accounts, 99 namespaces, 171 V1 OMS layouts, zero V2, six other-format rows. Compared to the earlier export: one ordinary value change, no added/deleted rows. Protected local snapshot SHA256 f42af073adcca9116403fd268ae0b30d96249e5fbdd22b2dee4297a95c4d243f. No production writes or user impersonation.
- Isolated real Chrome / actual AG Grid replay of all 171 saved schemas using original V1 and candidate V2 state helpers: 171 same ordered pin identities, 171 same visible order, 171 new optional fixture fields hidden, zero width mismatch records, zero errors. Local private report SHA256 ef7eea65298e2a16154ba7944c34eab6bb3fae9e31c57c6d906aad251fbf471d. Saved-schema replay is not a full live per-account/page catalog test.
- Current production permission registry, read-only empty-order projections: five rows with 70 visible registered IDs, zero missing IDs, zero permission-denied rows. Six native-format records untouched. Actual per-surface field catalogs may differ.
- Runtime guard now renders V1 on the actual authorized page before migration, checks ordered pin identities, renders V2, checks identities again, and refuses writes or reverts to V1 presentation if inconsistent. Ambiguous case stays read-only for column settings; original value/revision unchanged. Never silently guess a removed field's former identity.
- Isolated Chrome 4/4: product/inventory/procurement canary, inventory matrix, product legacy migration and cross-browser recovery, independent role/account ambiguous legacy row with no write and unchanged revision. 85/85 frontend regressions on candidate; exact-head CI required.
- Existing release gate: historical per-account current-schema rendering is not completely proven by the saved-schema replay. Do not equate replay with all 171 real page executions. No bulk migration. If Owner expressly approves a staged first-open release instead, retain live fail-closed migration and monitor per-record outcomes; any ambiguous record remains unchanged. Prior binaries must not be used for rollback after V2 writes unless grid preference writes are fenced or a compatibility backend is retained; no whole-table restore over subsequent staff edits.
