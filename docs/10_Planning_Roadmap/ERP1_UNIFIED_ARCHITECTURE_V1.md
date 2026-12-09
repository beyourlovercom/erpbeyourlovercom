# ERP1 Unified Architecture V1.0 — 三大公共层统一标准

Owner approval: 2026-12-09. Rule ID: ERP1_UNIFIED_ARCHITECTURE_V1. ERP1 only. Permanent reuse-first development policy; no new parallel ERP, new framework, blanket refactor, runtime release or data migration authorized by this document.

## 1. 永久规则
新增 ERP 功能前，必须先检查现有 UI 公共组件、业务服务及权限系统。有成熟实现的，直接复用；没有的，优先扩展现有公共能力。禁止无理由重复开发同类逻辑。
Apply the same reuse-first principle to fixes and upgrades in the affected scope. Preserve all existing Owner-frozen business, authorization, security, payment, real fulfillment, audit, CI/UAT and release rules. Ordinary business warnings must not become unauthorized business vetoes. No additional human reviewer, broad UAT or new mandatory tooling solely for this standard.

## 2. Three shared layers: retain actual module ownership
This is a modular monolith, not three new services. UI invokes existing authorized application endpoints. Server routes/controllers enforce authentication, effective permission and data scope; domain application services enforce actual business contracts and transaction integrity. Do not treat frontend button visibility as authorization. No controller/page/provider should become a second source of canonical business rules.
- UI: resources/js/Components, existing layouts and lib; page-specific composition remains in resources/js/Pages. Reusable behavior and account-scoped preferences stay in their existing owners.
- Business: app/Modules/<Module>/Application; use existing domain, infrastructure, provider and Experience boundaries in each module. Keep provider-specific transport and file format adapters in their existing owners; share canonical identity/calculation/state decisions, not unrelated provider workflows. Cross-module dependencies must use explicit service contracts rather than copied rules or cyclic dependencies. No new generic Engine folder or single giant service.
- Authorization: app/Modules/Identity/Application and existing User effective-permission contract; module route/controller/policy enforcement, resource and warehouse scope remain authoritative. Catalog/preset changes are additive, audited and preserve legitimate custom grants. Staff names, frontend visibility and global administrator bypass are not permission models.

## 3. R0–R1 verified starting asset register
Directly read 21 main source/standard files on 2026-12-09. Paths below are verified source entry points, not proof all pages already use them or current production has the exact main revision. Use the actual source and tests at each future change; register is intentionally scoped, not an exhaustive dependency inventory.

| Layer | Reuse entry point (relative to repository root) | Contract |
|---|---|---|
| UI | resources/js/Components/DataGrid/GlobalGrid.vue; resources/js/Components/DataGrid/OmsGrid.vue | Global grid composition and existing grid implementation, account preferences, filters, sort and pagination |
| UI | resources/js/Components/AppShell/GlobalFeedbackIsland.vue | Global transient feedback; preserve contextual blocking errors |
| UI | resources/js/Components/AppShell/WorkspaceTabs.vue; resources/js/Components/AppShell/WorkspaceKeepAlivePilot.vue | Workspace/tab lifecycle; retain scoped rollout, freshness and memory limits |
| UI/Shell | app/Modules/Shell/Application/WorkspacePreference.php | Account-scoped permitted workspace normalization and resume |
| UI standard | docs/ui/BYL_COMPACT_WORKSPACE_V1.md | Compact workspace, existing shared toolbar and layout rules |
| Business/Orders | app/Modules/Orders/Application/OrderService.php | Create/update/inbound persistence |
| Business/Orders | app/Modules/Orders/Application/OrderCoreStatusTransitionService.php | Core status transition contract |
| Business/Orders | app/Modules/Orders/Application/OrderWarehouseRouting.php | Allocation/routing and review reassignment |
| Business/Logistics | app/Modules/Logistics/Application/WarehouseFinalSkuResolver.php | Canonical warehouse final SKU resolution |
| Business/Logistics | app/Modules/Logistics/Application/AutoExactWarehouseSkuMapping.php | Evidence-backed exact mapping reconciliation |
| Business/Inventory | app/Modules/Inventory/Application/InventoryBatchSyncService.php | Inventory batch preview/confirm/identity |
| Business/Finance | app/Modules/Finance/Application/CostMaterializationService.php; app/Modules/Finance/Application/ActualShipmentCostSummary.php | Cost materialization and actual shipment cost summary, preserve financial contracts |
| Business/Sync | app/Modules/Orders/Application/Inbound/WooCommerceOrderNormalizer.php | Woo normalization, then existing OrderService persistence; preserve admission/payment rule |
| Auth | app/Modules/Identity/Application/ModulePermissionCatalog.php; app/Modules/Identity/Application/PermissionCatalog.php | Canonical modules and permission keys |
| Auth | app/Modules/Identity/Application/RolePermissionsService.php; app/Modules/Identity/Infrastructure/Models/User.php | Role updates and effective permission, preserve custom overrides |
| Governance | AGENTS.md | Authoritative Owner policies and existing release gates |

Existing release references: PR #918/#963 native UI and grid; #967 tab lifecycle; #971 workspace persistence; #1000 module RBAC. Historical ERP2 reference review #1097 is independent and not a dependency. Do not claim a pending candidate or historical release proves every page is compliant.

## 4. R2: development workflow and ownership
Before changing a feature, identify the affected UI component(s), domain service(s), route permission and data scope; choose reuse, extend, or new. If new, explain the actual missing contract and why extending an existing owner would be inappropriate. Record concise paths and decision in normal work package or PR description, not a second approval process.
- UI: use existing shared grid/form/control/feedback/dialog/layout/guide patterns if present; find actual component before creating a new one. Do not force grids onto non-grid views, combine unrelated forms, or remove needed business-specific controls.
- Business: reuse canonical service calls across controllers, exports, jobs and adapters; keep external contract adapters distinct. Preserve real SKU identity, inventory/financial truth, payment admission and provider-specific duplicate/reconciliation rules.
- Auth: reuse canonical permission keys and effective permission checks. Do not hardcode employee names or expand authority merely to avoid an error. Verify allowed and denied scope server-side; UI reflects the same authority.
- Test affected real paths, not unrelated modules. For shared changes, include representative dependent callers and relevant permission/data isolation/regression tests. Record exact code and release evidence in existing process. Documentation alone is not UAT or production PASS.

## 5. R3: risk register / targeted follow-up
No confirmed duplicate defect is asserted merely because similarly named components/services exist. GlobalGrid/OmsGrid are potential layered composition, not a duplicate to delete. WarehouseFinalSkuResolver has a legacy canonical resolver dependency: inspect callers and fallback semantics when working on SKU issues; never remove a valid provider adapter. KeepAlive is explicitly scoped; extend only with measured user need and fresh-data/access/memory checks. Finance cost materialization and actual shipment summary have distinct responsibilities; do not combine mechanically.
Priority for future affected work: (1) SKU, inventory, allocation, fulfillment and export consistency; (2) permission consistency across UI/HTTP/job boundaries; (3) shared grid/feedback and compact UI; (4) cost and sync consistency. These are inspection priorities, not validated bugs or separate new projects.
Open coverage: full repository symbol/caller census and duplicate analysis were not completed (code search returned no matches; direct reads were used). Do not delay existing work to exhaustively audit every module. Inspect the affected slice when a real need arises.

## 6. Roadmap and closure
R0 targeted main source inspection — completed (21 reads, limited scope).
R1 initial asset register — completed in this document.
R2 ownership/reuse standard — defined, effective after merge.
R3 targeted risk register — defined; no confirmed duplicate repair authorized.
R4 permanent AGENTS.md rule and this document — commit, PR, verify required CI/merge and main readback.
R5 continuous adoption in normal ERP1 changes; not an independent implementation backlog, no blanket refactor. Future justified improvements follow normal work packages and release approvals.
