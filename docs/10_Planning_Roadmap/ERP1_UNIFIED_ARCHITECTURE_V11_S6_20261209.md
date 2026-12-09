# ERP1 Unified Architecture V1.1 — S6 bounded consolidation
Owner approved five scoped items after S1–S5 read-only audit. Base: a93ef916ce09929aae5e77233322acdd3b188faf. No runtime release, actual provider requests, production order mutations, permission changes, schema changes, or new framework authorized.

## S6.1 P1 — review three historical permission exceptions
- IdentityFortify orders.content.update: narrower content editing for the inherited logistics preset, not orders.edit or delete; preserve custom-mode exclusion. Existing OrderAddressSyncTest covers this boundary.
- WooOrderManualSyncAccess: inherited Operations preset may import today with orders.view and sync.view; explicit sync.operate remains authoritative for custom-mode accounts. Preserve no historical/probe widening. WooCommerceInboundTest covers the preset/custom cases.
- LogisticsTrackingPushAccess: preserve config canary/general/off, formal active role-inherited operations/logistics/admin general mode and existing canary boundary. LogisticsTrackingPushControllerTest covers restricted and allowed roles. No changes to effective permission or external write policy.
- These are deliberate operation-specific authorization rules, not staff-name exceptions. Do not remove them or grant broader module keys in this refactor.

## S6.2 P1 — payment and finance
- WooCustomerOrderIdentity is a shared identity predicate; fresh authoritative DB reference checks remain fresh, while preview retains its loaded snapshot. Do not change payment eligibility, provider status or historic order exception.
- Share the identical provider-import revenue-ready SQL predicate through existing OrderAnalysisService. Preserve manual/legacy rules: ConfirmedLossProjection accepts a broader legacy amount_paid/refund combination than OrderAnalysisController. This difference is real; no evidence in this audit authorizes changing accounting classifications or existing reported figures. No complete equivalence claim. If a business discrepancy is demonstrated, resolve its policy separately rather than silently changing the results here.

## S6.3 P1 — classify all 22 native-table render pages
Static source reviewed (table contents, pagination, purpose). This item is selection, not mass UI migration.
- Three candidates for a future justified list-level Grid adoption: Kol/ImportPreview (independent paginated identity candidates); Logistics/HistoricalImport (paginated attempt/evidence previews; preserve actual approval and review states); SCM/Restock (main batch-tracking list only; do not replace detail/SKU reconciliation tables). The first two already serve specialized preview/review workflows; migration only when there is a real operational need and existing contracts can be preserved.
- Retain 19 pages as specialized forms/details/results/matrices/short previews for now: Customers/Import, Customers/Library/Show, Finance/OrderProfitShow, Identity/RolesPermissions/Index, Inventory/Packaging/Show, Kol/AffiliateWp/BindingActivation, Kol/AffiliateWp/Reconciliation, Kol/AffiliateWp/TencentImport, Kol/ImportActivation, Kol/OrderLinkPreview, Kol/Show, Orders/Show, Products/Barcode69Import, Products/MaterialNamesImport, Products/Show, Settings/Fx, Sync/WooCommerceInbound, Sync/WpApi, Traffic/BossDashboard.
- No Vue changes, no artificial mandate to migrate all native tables. Current static grid coverage unchanged.

## S6.4 P2 — customer monthly metrics
CustomerMonthlyMetrics provides the existing four identical metrics to both library and dashboard. Preserve calendar bounds, currency grouping, original joins and filters, FX and other page-specific projections. New cross-page regression test.

## S6.5 P2 — duplicate historical logistics, imports and audit
- Four historical evidence adapters reuse identical evidence helpers in HistoricalEvidenceIdentity; retain provider-specific order/tracking validation, raw inputs, evidence hash fields and source payloads.
- CSV and paste reuse existing RowNormalizer header/row processing; retain parsing and row-number behavior for each format, no SKU identity or inventory apply change. New equivalent-row regression.
- Domestic and overseas tracking return controllers reuse existing OrderOperationOutcome::recordTrackingImport; preserve order lookup, status-to-outcome mapping, actor/permission scopes, and original workflow results. No tracking API behavior changes.

## Verification
- Isolated US Mac git worktree at exact base; existing dependencies copied into isolated directories after matching both lockfiles; no .env or cached production configuration; SQLite :memory:, array mail/cache, existing synthetic/fake-provider tests.
- All changed PHP files linted; git diff --check PASS; actual Vite build + 30-tab build guard PASS.
- Initial environment run failed due missing build manifest; corrected by building the same candidate, initial focused rerun 225 tests / 2040 assertions PASS.
- Expanded final suite 447 tests / 6708 assertions, 446 passed, one failure in AuditFoundationTest::test_provisioning_audit_failure_rolls_back_user_and_role_assignment. Old CLI role choices differ from current role catalog; independently reproduced same failure on unchanged exact base a93ef916. No unrelated fix or deletion of test. No production/browser UAT or CI result claimed yet.
- Scope only: code candidate and PR; retain required CI and release gates. No runtime deployment or assertion of total architecture coverage.
