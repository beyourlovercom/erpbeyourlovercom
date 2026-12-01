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
