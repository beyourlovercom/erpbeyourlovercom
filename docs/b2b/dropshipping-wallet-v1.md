# ERP B2B Dropshipping Wallet V1.0 — staged implementation

Scope: company USD prepayment, bank transfer receipt confirmation, customer-specific published dropshipping price at order creation, reserve before dispatch, charge on actual shipment, tail freight correction. No online payments. MorePlus fulfillCharge is treated as operation + packing combined per Owner; neither is added to the customer bill. This is a business assumption, not an independently matched historical API sample.

## Implemented foundation

- Account per existing B2B company; financial receipt ledger, globally unique normalized bank account code + transaction reference, evidence and actor; no direct balance edits.
- Finance permission b2b.wallet.finance is independent, also requires accounting.view. No automatic broad salesperson or finance-role grants. Financial evidence visible only to finance; not returned by public quote sharing.
- USD integer cents, exact published price/revision snapshot, unique customer reference. Canonical existing OrderService used. Initial reservation = goods + USD 12 per item. Serialize mutations by account lock; duplicate shipment and bank posting protection. Recharge retries same receipt without crediting again. Eligible waiting orders re-reserve FIFO after recharge, no provider dispatch side effects.
- Single-package settlement reads existing ShipmentFreightEvidenceReader: confirmed USD bill > provisional verified MorePlus API > estimate. Only freight charged beyond goods; later corrections post signed deltas, no duplicate goods charge. Debt blocks new reservation; preserve confirmed evidence when API unavailable.
- Staff wallet page and authorized recharge endpoints, independent financial permissions, existing B2B detail link. Default feature disabled; no production creation or recharge permitted until dispatch gate certified.
- Common FulfillmentPaymentGate integration is fail-closed for linked orders. Existing unrelated orders retain existing payment path. Wallet dispatch deliberately hard disabled.

## Required completion before activation (R3–R8)

1. Complete canonical B2B order UI/import, strict customer authorization and address/warehouse validation. Ensure price snapshots cannot be mutated by generic order edits or reclassification.
2. Certify every dispatch/export/manual/return/retry entry, queue-time and worker-time rechecks, stock and order locks, single/multi-package and replacement semantics. Do not assume a provider order already accepted can be recalled; review pre-dispatch reserve vs label timing and hold capability.
3. Add transaction-safe shipment completion hook and scheduled freight reconciliation; ensure already dispatched orders settle even if account becomes overdrawn. Add safe cancellation/release, refunds/reversal, shipment-specific quantity allocation, and bank receipt attachment/proof workflow. Confirm live MySQL concurrency/idempotency and recovery.
4. Add staff order creation/resume UI, complete ledger export/audit and appropriate logistics status, separate authenticated customer portal (not public quote credentials).
5. All CI, isolated browser and real production read-only acceptance, backup/migration, explicit finance role grant, activation, staff guide. No production money movement before completion.
