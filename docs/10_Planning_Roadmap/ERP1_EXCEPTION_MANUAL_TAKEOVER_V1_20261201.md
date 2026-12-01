# ERP1 异常订单人工接管 V1

- Owner approved: 2026-12-01 (Beijing).
- Scope: ERP1 only; no ERP2, no Production writes, no actual provider POST.
- Execution provider for R0: GPT_WEB. Subsequent cross-module implementation must be serialized in this isolated worktree with explicit provider declaration.
- Status: R0 started; implementation, CI, UAT and release remain open.

## Permanent principle
ERP 管理的是业务订单，API 只是发货工具。API 的失败，不应该改变业务订单的身份及生命周期。

## R0 observed baseline
- MorePlus prepareCancelledRetry calls ParentFulfillmentReallocationService::reset and expressly requires a fresh child identity; split children are rejected to protect healthy siblings. This is the behavior to replace for API-only failure, not genuine reallocation.
- ShipOutMorePlusManualFulfillmentService already confirms actual tracking/outbound evidence on the same order; reuse its common ShipmentService and website sync handoff. Existing duplicate and approval checks require regression coverage, not blanket removal.
- Show.vue exposes resolve-workbench-exception and existing manual shipping actions; generic exception resolution alone does not establish a new attempt or manual ownership.
- Production read-only evidence: 9 highlighted orders acquired OMS IDs then status 6; 8 EzeeShip, one unclassified. Two Dec 1 batches: 12/20 cancelled with EzeeShip. Seven earlier original orders had insufficient balance. No historical business record is modified during this project.

## Frozen acceptance contract
1. R1: audit every provider exception/retry/archival entry; detach API-only recovery from business reset/archive/child creation. Keep actual business withdrawal policy independent. Hide/disable exception-specific archive workaround without removing legitimate explicit archival elsewhere.
2. R2: separate business identity from provider attempt identity. Preserve immutable historical submissions, OMS IDs, readbacks, payload hash and timestamps; explicit active attempt selection with revision fencing; provider-specific unique reference only if required. Readback, queue membership, batch and tracking must use current relevant attempt rather than sticky historical cancellation. Migration design and provider contract must be verified before implementation; no destructive history rewrite.
3. R3: authorized logistics manual takeover, manual warehouse reference, real tracking confirmation, and explicit retry preparation on same order. Persist operator/time/reason; stop automatic create during takeover. Reconcile remote uncertain/active/shipped attempts before another dispatch; retry is not proof of shipment. Use actual existing carrier/tracking evidence and shared sync handoff; no duplicate fulfillment.
4. R4: review all overseas adapters and all order kinds; reuse existing permission and stock contracts, protect healthy split siblings, keep normal queues and counters mutually exclusive; implement actual provider entry tests (not helper-only).
5. R5: read-only reconciliation of existing exceptions including old A/B/C identities; no automatic archive, merge, delete, stock release or accounting rewrite. Produce per-order safe recovery decision; separate Owner authority required for real mutation.
6. R6: isolated Dev browser UAT, tests for stable business identity, manual takeover preventing automatic POST, failure/retry history, stale readback, duplicates, uncertain writes, stock/accounting and Woo linkage, permissions and concurrency, split siblings, queue counts, provider adapters. No live integrations or Production data writes.
7. R7: only after CI, Owner UAT and explicit release; verified backup before migration, changelog and rollback/readback.

## Non-goals
Do not change warehouse allocation approval defaults, rewrite historical financial data, create fake tracking, or bypass independent external-dispatch safety. Do not claim PASS before evidence. Existing real split/reallocation/replacement behavior remains intact.
