# ERP Performance V2.0 — production release contract

Scope: reuse the existing ERP1 Inertia/Vue workspace, not ERP2 migration.
Base: 25ae0a7dfb42cebb9616e5913301e7aa702b5b2b (US Mac production at intake).

- Production PHP-FPM already has OPcache and the existing KeepAlive production flag enabled.
- Preserve the 30-tab UI, 8 mounted component limit and 16 MB snapshot budget.
- At most 16 exact query snapshots total, 3 per component; operational data expires after 30 seconds, other admitted data after 60 seconds. Keep UI scroll separately. No background business prefetch, no external calls, no role/permission bypass.
- Shared sidebar, domestic/oversea status tabs, inventory views and collaboration partner tabs reuse the existing permission-scoped navigation path. Uncached or expired data follows the canonical controller. Business writes invalidate snapshots.
- Only generated fingerprinted frontend assets receive immutable cache headers. Preserve request ID and static 404.
- Keep existing production business integration, database, queue and worker configuration unchanged.

## Release gate (exact merged SHA, existing approved deployment flow)

1. Verify current symlink and exact source SHA. Record production health, origin/public timings and prior Nginx config hash.
2. Build the candidate in a new immutable release; reuse verified dependency locks and original production shared configuration/storage links without copying or printing secrets. No database migration is needed for this change.
3. Before activation, create candidate-local bootstrap/cache/views with restrictive permissions. Run route:cache and view:cache using that candidate's actual production environment; compare route:list before and after (method/URI/action/middleware, normalizing generated names). Never copy the synthetic route cache or cache a production secret-bearing config into Git.
4. Existing storage is shared. The new config/view.php opts into per-release view compilation only when that local directory exists; do not clear shared production views. If VIEW_COMPILED_PATH is explicitly configured, verify it is candidate-local before view:cache.
5. Keep previous release and hashed assets available through the existing rollback/release process; validate the candidate Nginx template against the active non-secret configuration and apply only the asset cache diff. nginx -t before reload, preserve request ID. Never restart Chrome or DB.
6. Activate with the existing atomic current symlink release mechanism after CI and authenticated isolated browser checks. Run read-only origin/public health, assets and representative authorized UI regression; confirm no unexpected requests, JS errors or 403.
7. Rollback: restore prior symlink and prior Nginx config, validate and reload Nginx as needed. Do not roll back database or change integration flags.

## Candidate evidence

US Mac public /up 190–231 ms TTFB, origin /up 92–114 ms, before change.
Synthetic production-env local PHP with OPcache: about 11.2 ms uncached vs 10.6 ms cached; 694 route records equivalent and 32 compiled views. Not a real production timing comparison.
The browser test requires zero business navigation GET on admitted repeat sidebar/local-tab visits; report real timings without claiming fixed 50/100 ms. Existing browser guard blocks external requests.

Run:
- npm run build
- npm run test -- resources/js/lib/workspaceKeepAlivePilot.test.ts resources/js/lib/workspaceTabs.test.ts resources/js/lib/workspaceViewState.test.ts resources/js/lib/workspaceHotCache.test.ts resources/js/Components/AppShell/GlobalNavigation.test.ts
- node --test ops/production/runtime/nginx-asset-routing.test.mjs
- bash ops/production/runtime/benchmark-performance-caches.sh (no .env, synthetic SQLite, local-only)
- BYL_E2E_SUITE=workspace-performance BYL_E2E_BROWSER=chrome npm run test:e2e (installed Chrome in a separate disposable headless profile)
