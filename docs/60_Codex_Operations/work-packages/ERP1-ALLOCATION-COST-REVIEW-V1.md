# ERP1 Allocation Cost Review V1 — R0 / R2 policy checkpoint

Owner authorization 2026-12-01: R0–R5 development through isolated human UAT; core goal reduce logistics costs. ERP1 only. No production/shared Dev release or data changes.
Base main dadcfb3f8a76ba9ea4213eeff6efa42ae9381a65. Independent branch feat/erp1-allocation-cost-review-v1-20261201 (US Mac mini). Execution provider GPT_WEB; local Codex declined under OWNER_CODEX_REWRITE_ONLY_2026_11_13; no override attempted.

## R0 observed integration points
- AllocationPlanCostConfirmation::confirm recalculates authoritative resolved physical plan, stores cost_confirmation in plan_snapshot and records audit.
- FulfillmentAllocationSubmissionService::persistAndMaterialize uses it for manual/recommended submit, then creates root/derived execution orders, procurement and warehouse reviews. Insert review decision atomically before execution eligibility; do not fabricate existing logistics approval.
- AutomaticAllocationService::allocate is an independent path using reservation + ShipmentService::saveDraft; it does not call persistAndMaterialize. Inventory all entry points before enabling the gate, including batch/quick allocation, queue queries, exports, provider push and shipment confirmation.
- FxReferenceSettingsService::convertToCny is canonical reference FX. Supply a valid USD conversion from this service, freeze conversion with snapshot; no hardcoded FX.
- Settings controller pattern: OrderWorkflowStatusSettingsController with version and audit. RateCenter uses system.permissions.manage permission, but cost-review admin authorization must be independently validated.
- Rate completeness is not established by deployed Rate Center navigation; do not treat draft or partial rates as complete.

## Implemented (not wired)
AllocationCostReviewPolicy consumes only the existing exact quote schema. Disabled = no new requirement. Enabled = strict above USD threshold (default 20; compare displayed cents), >=2 distinct physical warehouses, incomplete cost, or missing USD conversion. Unknown/partial/inconsistent subtotal stays unknown, never zero. OUTSOURCE maps to FACTORY for physical-warehouse counting per existing quote resolver; verify this choice with real plan integration. No dispatch authorization, settings persistence, routes or database changes yet.

## Cost reduction acceptance
Show exact selected plan segment costs and reliable feasible alternative costs only where same physical SKU quantities/destination and comparable approved rate coverage, stock and service eligibility are established; separate estimated savings from actual invoiced costs. No forced cheapest option, no fictitious savings, no automatic rerouting. Administrator may approve or reject with reason and optional separately audited actual fee. Track root-family estimated savings with no double counting. Keep normal downstream domestic/overseas review independent.

## Verification
Direct source bootstrap, PHPUnit executable from isolated USPS UAT dependency tree (no Laravel app bootstrap / no production environment):
- php -l new service and unit test: PASS.
- PHPUnit --no-configuration --do-not-cache-result --bootstrap [new worktree policy] [new worktree test]: 6 tests / 20 assertions PASS (disabled; threshold boundary; multiwarehouse; same warehouse segments; missing/partial/inconsistent data and FX; combined reasons).
- No feature/DB/browser regression or actual cost-saving measurement yet.

## Remaining R0–R5 gates (OPEN)
R0 complete entry-point / dispatch inventory and verify real rate coverage. R1 persisted admin-only global switch default off; threshold validation and audited concurrency semantics. Define disabled pending review behavior with no fabricated approval. R2 connect pure policy to canonical submission and automatic/batch paths; freeze root family revision and ensure no shipping bypass. R3 compact queue next to pending allocation and feasible alternative comparison; R4 authorized approve/reject using existing safe lifecycle, audit, stale/duplicate guards; R5 isolated DB and browser regression, role tests, build/CI; actual synthetic admin login and UAT handoff only after safe isolation verified. Never mark current work as UAT-ready.

## 2026-12-01 R1–R4 integrated candidate (GPT Web / US Mac mini)

- R1: additive singleton settings migration; administrator/super_admin role check, default OFF, USD threshold 20 adjustable, revision-based save, stable audit. Integration readiness config stays false; only synthetic tests override it. Closing with pending items requires explicit confirmation; staged proposals are returned to pending allocation, with per-order audit, not auto-approved or dispatched.
- R2: existing canonical manual/recommended submission now stages exact quote/snapshot in fulfillment_allocations.cost_review_pending before any derived shipments or procurement. Whole-root review, no duplicate submit, unique per-attempt decision token and order fingerprint. Quick/batch reuse same service. Pending proposals removed from ordinary queue. Common shipment and outbound fence rejects pending review; direct root warehouse changes are redirected to complete allocation while enabled. Automatic apply currently returns a visible manual-review requirement (no automatic materialization), old assisted recommendation redirected. Complete automatic low-cost fast path and all noncanonical provider/replacement/return entry points remain open.
- R3: administrator-only paginated review/settings page linked from pending allocation, status/reason/segment cost and read-only alternative comparison. Candidates use existing fulfillment planning, resolved identities/quantities, stock gate, canonical quote and USD FX; incomplete or manual-only warehouses excluded, unverified/unexamined counts disclosed; cap 12 candidates per request. Real browser UX, shared-grid parity and live rate coverage are not yet certified.
- R4: admin approve/reject API and buttons, required reason, optional reported USD stored separately (no accounting writes), locked revision/quote/stock revalidation, materialize once only after approval; reject returns to Vita queue, stale requests refused. Existing warehouse review remains independent. Cost confirmation audit stays with original submitter; approval separate.
- R0–R4 code candidate only; no production/shared Dev changes, no merge or push. Exact prior core 2255b0b6 unchanged. Worktree has independent cloned dependencies, reflection resolves candidate file, only APP_ENV=testing in-memory SQLite, no real provider/OMS/Woo/payment/email writes.

### Verified
- New actual HTTP/DB tests: 5 tests / 92 assertions PASS, including admin settings/role denial, stale settings, root A/B hold and single materialization, rejection/reapply/old decision token, confirmed OFF returns pending without shipping, quick/batch/direct draft protection, read-only alternatives authorization/unknown, complete rate evidence and lower-cost reallocation.
- Synthetic complete-rate example: 210 CNY / USD 28 selected factory, DE 55 CNY / USD 7.33, savings USD 20.67. Changed supplier rate invalidates approval; rejection then DE plan is submitted without new cost review, preserving pending_review logistics state. Not actual production savings.
- Wider exact candidate PHP 64 tests, 922 assertions, 63 pass / 1 fail: AutomaticAllocationV1Test::test_manual_override_releases_automatic_reservation_and_becomes_manual expects redirect, receives 409. Identical failure independently reproduced on clean dadcfb3f baseline (one test, 2 assertions, 409). Do not declare regression suite green.
- Initial new tests caught audit reason validation; stable code fixed, human note kept in audit payload.
- Final Vue TypeScript typecheck PASS (exit 0).

### Open before R5/Owner UAT
Finish exhaustive actual entry/dispatch/export/child-reallocation coverage and auto-apply policy, review queue compact/shared-grid visual, actual approved-rate coverage, production-size DB concurrency/performance (singleton lock), regression/CI and isolated real browser authentication. Savings cumulative reporting not implemented; audit retains original evidence for later analysis. Integration readiness false until these gates are completed; no production migration/enable or release authorization.
