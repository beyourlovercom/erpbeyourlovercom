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


## Tracking Center V2.0 T1.3–T5 — 2026-12-12

- Reused #1133, no second tracking database or provider engine. Merged main f52813f4 preserving existing independent scheduler work.
- Two authorized bounded read-only batches to the existing provider's documented form endpoint: 8/8 + 12/12 unique exact tracking matches, HTTP 200, 61 + 198 real history events. Eight historical exact English "out for delivery" events in eight shipments; no current out-for-delivery sample. No credentials, shipment numbers, raw responses or signatures recorded in this evidence. Production database and activation flags unchanged.
- HTTPS remains unverified (prior TLS/443 failures). Support administrator-configured HTTPS with normal certificate verification; restrict legacy HTTP to the fixed previously authorized provider URL, independent explicit cleartext flag. Read-only canary approval is not production polling activation.
- Store only allowlisted, date-validated, deduplicated recent history (up to 100 events per shipment), sanitized descriptions/locations and source timestamp in existing delivery evidence; remove signature fields and redact known signer names, phone/email-like strings. Free-text carrier descriptions still require normal order access permissions. Provider timezone is not claimed. Separate signed/returned states from ERP fulfillment/accounting status.
- Extend existing scheduler, 25 scanned per 30 minutes, per-identity due cache (4h dispatch, 6h information/customs/exception, 12h transit; delivered/confirmed returned stop within current 90-day rotation); bounded retry after failure. Effective interval depends on queue rotation. No new schedule, no storefront status or inventory writes. No bulk production activation.
- Four optional read-only fields in existing order grids: 物流进度、最近物流更新时间、物流最新轨迹描述、运输天数. Details show separate parcels and historical events with unsupported/no-data distinctions. Existing tracking links remain. Do not send API requests from grid/detail.
- T6 remains gated by exact-head CI, actual isolated Owner inspection, separate production release and approved secure or explicitly restricted transport activation. No production config writes here. Additional provider integration out of scope.
