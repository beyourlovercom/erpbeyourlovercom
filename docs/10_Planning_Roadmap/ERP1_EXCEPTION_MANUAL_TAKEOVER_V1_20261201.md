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

## 2026-12-01 implementation checkpoint (not UAT)
- R1/R3 partial: the old MorePlus retry-prepare endpoint now performs signed cancellation proof and local manual takeover; it preserves the same order, shipment, allocation and immutable attempt, permits actual split children but not the mother order, records actor/time in operational marker, and performs no provider POST. Existing one-shot ledger continues blocking duplicate create. Overseas exception view no longer exposes bulk archive. Marker projection shows takeover; existing manual shipment action remains available. Independent legitimate archive/reallocation outside exception view remains unchanged.
- R2 remains OPEN: migration 2026_10_29_000001 enforces unique order_id and order_no. Do not drop unique constraints alone. Active attempt selection, provider contract, stale readback and all dispatch/batch/queue consumers require coordinated implementation and regression coverage. The current milestone does NOT enable repeat API POST.
- R5 first read-only snapshot: 20 MorePlus exceptions, all 18 pending rows have no ERP tracking or shipped_at. 10 EzeeShip cancellations (7889,7903,8621-8628), 2 unclassified cancellations (7791,8556), 3 duplicate cancellations (7960,7957,7913), 3 pre-create skips (8042,8377,8432), 2 already shipped (7795,7972). For EzeeShip and unclassified: verify provider history and manual takeover on current identity, no re-POST until verified. Duplicate: reconcile existing OMS, no new order. Pre-create: correct stock/approval and use existing safe pre-create release. Shipped: reconciliation only, no second dispatch. Nine pending child rows have active parents, C42930-007B has a pending sibling, and shipped 7972 belongs to a completed parent with three shipped children; do not merge/delete/archive these identities. Inventory and finance reconciliation remain open. No real records modified.
- Tests: 81 PHP tests / 428 assertions (CanaryDispatchService + OMS readback) PASS on isolated SQLite; grid action test 14 PASS. Full CI, provider coverage, browser UAT not run/passed at this checkpoint.

## R3/R4 shared takeover checkpoint
- Unified local takeover route for all five overseas warehouses (DE, US-NY, US-SM, US-LA, CA) keeps original order/shipment unchanged and records audit actor; no provider call. Takeover does not certify cancellation or authorize new warehouse create, particularly for uncertain/in-flight requests.
- The shared AllocationDispatchFence now rejects new automatic claims for a takeover-marked order; CA also checks under order lock immediately before create. Queue predicates preserve pending takeover rows in exceptions and exclude them from review/stockout/pending/issued; actual shipped remains separate. Generic takeover UI uses explicit confirmation. Existing provider-specific MorePlus cancellation proof path remains available for eligible rows.
- Tests: isolated SQLite 200 tests / 3385 assertions PASS (workbench, ShipOut dispatch/readback, CA and DE batch). Vue grid component 14 tests PASS; vue-tsc PASS. No live provider writes or UAT. New 5-warehouse test checks operator permission, same order/shipment attributes, marker, queue destination, and shared dispatch fence (not individual provider actual CREATE path).
- R2 remains OPEN: provider exact reference contract and transport / readback consumers still use one-shot identity; 27 app files reference the ledger. No unique constraint removed, no second POST authorized. Need per-attempt selection, new reference contract, and stale-read isolation. All adapters actual worker and manual tracking UX, historical inventory/financial reconciliation, isolated browser UAT also remain open.
