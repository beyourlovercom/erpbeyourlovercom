# ERP1 Speeda / Hualei R6 — delivery evidence
Date: 2026-12-11. Scope: ERP1 only. Development candidate, not production activation.

- Reuses DeliveryEvidenceIngestService, ShipmentCarrierBilling, audit and carrier ledger.
- Documented POST selectTrack.htm, limit 5 requests/second; candidate rate 4/s/process, single sync lock, 25 shipments/run.
- Exact shipment tracking match; no guessed reference, no shipper/recipient details or signatures stored. Current status, carrier reference, provider checkpoint time, event count and source retained.
- Uses GB18030 decoding when UTF-8 invalid; unknown/ambiguous state, mismatched response and HTTP failures never produce a status.
- Auto job only writes delivery evidence after separate apply gate. No dispatch, Woo write, order aggregate reconcile, inventory or financial cost change. Canonical in_transit remains unchanged for out-for-delivery; carrier ledger shows substage.
- Historical manual evidence and delivered status protected, older same-provider checkpoints rejected. Recent 90-day rotation, up to 25 per 30 minutes. Manual scoped canary uses exact shipment IDs.
- Real read-only API verification on five existing ERP1 shipments: all matched, four delivered, one in transit. No production DB write. The printing endpoint returned a valid PDF for lab10_10; A4 returned non-PDF. This is interface evidence only, not R4 implementation.
- Four flags default false: SPEEDA_TRACKING_ENABLED, SPEEDA_ALLOW_CLEARTEXT_TRACKING, SPEEDA_TRACKING_APPLY_ENABLED, SPEEDA_TRACKING_SCHEDULE_ENABLED. HTTPS on supplied ports failed; use a verified secure carrier endpoint or explicitly approved restricted transport before production activation. No password sent in this task.
- Production release requires CI, isolated browser acceptance, release approval, DB backup, exact canary preview/apply/readback, and review of scheduler scope. No automatic release.
- R3–R5: selectAuth.htm customer/account IDs and permitted product IDs not yet verified; provider must supply confirmed customs declaration and channel policy; reuse WarehouseOrderReference, DomesticDispatchEligibility, WarehouseFinalSkuResolver, existing permissions and domestic workflow. Preserve Excel fallback. Create ACK does not mean physical dispatch; do not retry an uncertain create. R4 uses carrier order ID, not ERP order ID. Never expose a raw arbitrary-order-ID label endpoint.
