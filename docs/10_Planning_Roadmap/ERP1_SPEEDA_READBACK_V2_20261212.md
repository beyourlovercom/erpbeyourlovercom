# ERP Speeda API V2.0 — manual order readback (R1 / R2 preview)

## Scope
Pause outbound create; preserve existing human Speeda submission, ERP tracking draft and Vita website sync. Do not change customs, dispatch rules, shipment status or customer communications. Query only domestic operational pending 4PX orders, batches of at most 25; operator RBAC and request throttle. The pending workbench replaces outbound candidate button with a read-only query. No new menu/schema; no automatic write or scheduled task in this PR.

## Evidence
Production endpoint getOrderTrackingNumberBatch.htm, form POST with comma-separated documentCode, returns HTTP 200 success=true code=200 data list. Exact positive reference matching is mandatory. Negative rows may echo the whole CSV and arrive out of request order; they never prove absence, and must not be assigned by response position. Unrequested/duplicate positive IDs or duplicate tracking across references fail closed. Multiple child numbers or different service/transfer numbers require review.
Read-only real evidence: C42008-007 and C43258-007 matched with provider IDs 4880321 and 5524455. Current domestic pending C43322-007, C43328-007, K26121203-007 not confirmed. No new records or tracking writes. Provider response does not attest account ownership; don't conflate a public exact-reference readback with authorization to auto-apply. Require account-scoped contract/independent identity proof and real positive pending example before unattended writes. ERP ID and provider ID are separate fields.
Existing official document includes batch and tracking queries and PDF print, but no confirmed actual settlement fee/currency/chargeable-weight read endpoint. Do not treat declared value or order_cargoamount as actual freight.

## Roadmap
- R1 batch read-only adapter, strict parser, real positive and negative evidence: local PASS.
- R2 pending UI preview and RBAC: candidate, no automatic tracking write. Next reuse canonical ShipmentService tracking draft with independent match, transaction/recheck, non-overwrite and duplicate guards. Keep shipping separate.
- R3 every 10 minutes: implement bounded fair scan, independent readback flag, overlap guard and audit only after R2 gate; outbound create flags remain false.
- R4 reuse verified label and separate PR #1133 tracking evidence; reconcile latest branch, avoid duplicate implementation.
- R5 confirm provider actual cost, currency, chargeable weight contract; independently validate, no fake cost.
- R6 CI, release authorization, database backup, immutable build and production browser checks; actual positive pending order confirmation required. No production deployment by this PR alone.

## R2–R4 candidate follow-up
- Rebased by merge on production main 13d12d4e; fixed the console Pint gate which caused two failed CI jobs.
- R2 explicit account-reviewed application: exact ERP reference and provider result, HMAC local-facts token, fresh readback, per-tracking lock plus order/shipment transaction and rechecks, existing shipment draft service, separate audit event. No overwrite of different or duplicate tracking, no physical shipping or Woo sync. The operator must independently verify order/number in company Speeda account; the anonymous API is not account-scoped, so cannot enable unattended application based on it.
- R3 default-off SPEEDA_READBACK_POLL_ENABLED, bounded 25 records every 10 minutes, rotating cursor, overlap protection, 30-minute evidence cache, no shipment mutation. Pending list displays cached status for authorized operators only. One-click fresh query for review. SPEEDA_READBACK_APPLY_ENABLED independently gates manual apply.
- R4 default-off SPEEDA_READBACK_LABEL_ENABLED plus existing SPEEDA_LABEL_ENABLED; print only for current 4PX factory shipment with independently recorded matching ERP tracking and exact positive batch result, reject ambiguous/multiple child labels. Reuses existing PDF validation. PR #1133 is still open; do not duplicate or claim its tracking evidence deployment.
- Latest production read-only preview still returns no confirmed tracking for C43322-007, C43328-007, K26121203-007. No actual tracking writes, provider create or schedule enabled. R6 still requires explicit release, full CI, production positive order and account/transport verification for unattended application.
