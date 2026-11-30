# ERP1 MorePlus 全自动发货闭环 V2.0 — 2026-11-30

EXECUTION_PROVIDER: GPT_WEB
Scope: ERP1 only. Preserve all ERP2 artifacts; no external OMS POST, no new warehouse orders, no global immediate tracking change.
Base: origin/main 0f460a1c (contains production #992).
Production read-only verification: 30 existing MorePlus shipments pending with stored Tracking; signed exact OMS list/detail verified 18 shipped, 10 processing (3), 2 awaiting (2). Four of 18 already have completed order status: 8075 (Woo child of 7904), 8362/8366/8367 (collaboration). Pending queue 8444/8445 both had OMS IDs and Tracking and last readback visible status 3; the previous query excluded them once Tracking was present. Do not store full tracking/recipient payload.

R1/R2: continue polling pending shipments independent of Tracking, preserve cancelled terminal quarantine, retry verified-but-unresolved outbound evidence, use existing verified completion with system actor and no provider POST; preserve exact outbound/parcel proof, original real date, approved warehouse and existing stock reference service.
R3/R4: explicit operator UI Tracking save intent; other manual warehouses reuse existing domain services; MorePlus uses exact OMS verification or pre-existing explicit outbound-reference confirmation. Keep existing permission and review gates; pending/issued single and bulk confirmation; same footer and one-use preview token, per-order results. Do not re-create OMS orders.
R5: scoped new overseas immediate switch default OFF, durable existing outbox before immediate sync, existing canonical root/child aggregate and remote all-package proof. Existing periodic tracking compensation remains. OPEN: dedicated order-status retry for transient status write / remote tracking-evidence lag must be verified before activation; do not enable global immediate flag.
R6: read-only production inventory completed. OPEN: backup, controlled real-data apply, separately reconcile four completed-order/pending-shipment mismatches (preserve original completed and root status; no generic reset; no repeat notifications). No historical apply performed.
R7: local PHP/TypeScript/frontend tests and build evidence; exact PR CI, independent isolated browser UAT, production release/real-order gates, readback and changelog remain OPEN. Never label this work as production released.

