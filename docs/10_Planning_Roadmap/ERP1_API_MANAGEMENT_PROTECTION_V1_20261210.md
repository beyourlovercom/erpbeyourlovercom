# ERP1 API Management & Protection V1.0

Status: release candidate; not a production acceptance record.

## Permanent rules
- API changes are denied by default. Exact host-pinned Owner account identity, current login password, independent unlock password and explicit confirmation are required. A grant is session- and API-scoped, expires after ten minutes, and is consumed once. No automation, AI, ordinary administrator, CLI setup command or deployment is authorized to unlock.
- Existing runtime API configuration is initially sealed without changing its values in a destination-local encrypted vault outside the release, storage and backup directories. Do not copy the vault or Owner pin between environments. Never log/export plaintext credentials. Host filesystem and database root access remain outside the application trust boundary.
- A locked API continues ordinary business operations. WooCommerce read/write authentication circuits are independent; three authentication failures pause affected operations; five-minute read probes and a single legitimate queued order write trial are allowed. Never fabricate a write probe, rotate credentials automatically, or discard queued intents. Other providers are inventoried, not represented as having the same runtime circuit.
- At the native MySQL DatabaseRestorer boundary (including the formal Windows first-import runner), isolate source credential table data and preserve destination WordPress and warehouse connections by stable warehouse identity. Only the authenticated same-target pre-restore snapshot rollback path replays exact target credentials. Source credentials must not become destination credentials. External direct SQL restore tools require separate integration and verification.
- No production release without verified backup, exact-head CI and environment preflight. Owner must initialize the separate password directly in the authenticated UI. Never reuse a password transmitted in chat.

## Release gate
1. Compare exact-head CI and regression results against main. Existing frozen architecture baseline drift must be reported, not silently waived.
2. Run an isolated MySQL restore rehearsal and verify the destination credential identity. Validate the formal Windows migration path and vault permissions separately.
3. On production, back up database and host configuration privately, then seal existing values without displaying them. Configure the exact Owner identity and destination-only vault path. Compare all sealed config values before/after in-process; emit only equality results.
4. Switch release only when all gates pass; restart queue workers with the normal release mechanism. Verify authenticated settings/API page, normal read-only business connections and denied old credential update route. No actual provider mutation for testing.
5. Owner personally initializes independent password; real unlock/relock acceptance can use a controlled non-production credential scope. Document outstanding unsupported providers or entry points.

## Evidence (development, 2026-12-10)
- Independent branch from main 25ae0a7d (PR 1108).
- API inventory: 16 groups plus four existing warehouse connection rows; no invented customer connections.
- Canonical historical database backup credential-isolation preflight passed without database restore or source modification.
- Focused joint regressions, frontend build and CI tracked in the pull request. No production credential changed.

## R6/R8 continuation evidence (2026-12-10)
- Both failed CI jobs at 8fa93272 stopped on routes/console.php Pint; fixed in 6a498cce. The actual Windows first-import script calls DatabaseRestorer directly; protection now lives in the native adapter. The exact same-target authenticated rollback uses its separate verified-snapshot path.
- Native MySQL 8.4.11 synthetic import on US Mac mini passed: existing target credentials preserved, warehouse identity remapped, empty target credential tables isolated, target rollback and business rows verified; isolated temporary SQL removed.
- 007windows exact-code bundle verified, Windows native PHP credential-filter fixture passed. Dedicated MySQL test on an unused loopback port could not verify the connection under the current host policy. The temporary server and datadir were removed. The authorized port 3320 is occupied by the existing business instance; no stop, firewall change, or live database test is permitted for this rehearsal. Windows native full restore remains unverified.
- Latest production main PR1109 merged into the branch; production not switched. Owner binding and existing four warehouse rows verified read-only. WordPress Connector currently has no persisted DB configuration row, so its environment fallback is also included in the seal.
