# ERP1 Global Grid Action Preferences V2.1

**Scope:** column settings for the registered **row-action** column only. Legacy tables, unrelated columns, detail forms and page/header batch controls are not changed. This PR is a **module batch**, not a claim that all ERP row-action renderers are registered.

## Existing contract

- Keep the established account + namespace preference row, stable column IDs, revision-based writes and account outbox; no migration or new store.
- Per-view constants name actions. Do not use labels, translation strings, DOM, current row contents or returned current page as the registry. The original callback and role/status rules still determine which actions the row supplies.
- Newly introduced actions use `legacyVisible:false`. `existingGridAction` is for deliberately inventoried historical actions only. Old tabs sending their current revision can still update the layout without deleting action choices; stale revisions continue to conflict. Unknown IDs can persist without granting access.
- Cross-namespace reuse remounts the actual grid so revision, outbox and displayed actions cannot be inherited by a different view. Fixed IDs continue to come from the V2.0 existing-layout resolver.

## Batch coverage

| Domain | Registered renderer / actions | Existing scope preserved |
| --- | --- | --- |
| Domestic fulfillment (existing namespaces) | Pending/all: download label where eligible, enter tracking, confirm shipment, reopen, reject, website sync. Review, stockout, frozen, today and current carrier views: original per-view actions. Exceptions: resolve/view order. Outsource template: view/start/purchased/save logistics/receive/release/view or create procurement. | Original permission props, workflow status and actual provider eligibility. No new non-functional callbacks or legacy tabs. |
| Overseas fulfillment | Existing `grid.logistics.oversea.<view>.global.v1`; per-view pending/issued, review, exception, stockout, and prior native operation. | Same checked handlers. The shared renderer no longer advertises an operation if that caller omitted its callback. |
| Other logistics | Allocation plan, allocation-cost review, logistics recheck, awaiting/tracking/exception progress, Tingon shipment edit. | Existing original authorization and predicates. Tingon retains its existing progress navigation. |
| Orders | Master order grid and Orders Index Global Grid: view and optionally resolve an eligible exception. | Current route/view namespace and original row-access checks. |
| Products | Product master view/edit/delete; Tags details/retry; monthly-cost staging quick confirmation; unbound SKU material link. | Existing product/admin access only; historical confirmation/dialog behavior unchanged. |
| Procurement | Purchase list: view and eligible source-order link. | Old route, mobile fallback and order field projection unchanged. |
| Influencers | Main influencer Global Grid: view / edit where eligible. | Same `canOperate` gate and compact menu. |

## Not part of this batch (remains original)

Warehouse inventory action templates, packaging and restocking, Orders Archive/Trash/detail and affiliate submodule row slots remain at their current behavior; do not turn on an automatic global policy. Other custom/render-function, finance, user administration, CRM, marketing and synchronization actions need separate typed registries and module UAT. Any visibly required column remains required under the original grid contract.

## Validation and release/rollback

- Exact-head frontend/backend tests and real Chrome fixture evidence are separate from Owner visual review.
- Confirm preserved account / view isolation, original callback permissions, older tabs and fixed ID data on the actual approved ERP paths. No real shipment, audit or shop sync clicks during UAT.
- Do not deploy a mutable old backend with the V2.1 front-end. For an operational UI rollback, keep the action-choice compatibility/validation changes in **both** UserUiPreference service/controller while restoring only the UI. An unconditional older server rollback accepting layout writes can discard newly persisted action choices; account preference writes must stay protected until compatible backend is present. No data reversal necessary.
