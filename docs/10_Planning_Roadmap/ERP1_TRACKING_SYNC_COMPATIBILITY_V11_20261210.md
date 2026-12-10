# ERP1 Tracking Sync Compatibility V1.1

Owner scope: R1–R7, 2026-12-10. No API credentials, new shipment, inventory adjustment or website product mutation.

## R1 real production inventory (read-only)
15 logistics carrier masters: 4PX, DHL, USPS, UPS, FedEx, Canada Post, SF Express, Singapore Post, POSTNL international, Weship, KingTrans, JD, 德邦, 唐歌, 中通快递. Preserve independent historical KingTrans and 唐歌 rows. Existing production mapping list had 9 entries. Official public directory evidence: https://carriers.aftership.com/deppon ; https://carriers.aftership.com/360lion ; https://www.360lion.com/ ; https://www.aftership.com/docs/tracking/others/supported-couriers (KingTrans exact name not found); https://carriers.aftership.com/jd ; https://carriers.aftership.com/zto. Public carrier pages are not proof that the live account supports every tracking API connection. Production AfterShip Tracking API key is not configured; no automated live directory/API check is claimed. Verify uncertain/new mappings in official directory and site plugin, use other if unsupported. Existing Woo connection remains unchanged.

## R2–R4
Carrier master nullable aftership_slug with additive backfill, editable from existing carrier list/detail. Unknown unreviewed carriers fall back to other and display 待核查; staff may save a verified slug or explicit other. Shared resolver for automatic/manual/order-detail write, live readback and tracking evidence. Other must not reverse-map to a real company. Existing optional bindings retain idempotency; invalid/missing local line IDs use order-level package; typed pre-PUT line association conflicts retry with empty bindings; true remote status/carrier conflicts still fail closed.

## R5 refreshed historical cohort, read-only (2026-12-10)
Previous 11-record exact cohort: C42158, C42401, C42417, C42421, C42460, C42584, C42636A, C42682, C42693, C42695A, C42752.
- Independent remote tracking + completed verified for C42158, C42417, C42636A; not newly written by this development.
- C42401, C42421, C42460, C42584, C42682, C42693, C42752 still missing tracking and Woo processing.
- C42695A same 1Z tracking number, ERP USPS vs website UPS; Woo completed. Do not silently overwrite.
- Nine records operationally archived by account ID 18 during 2026-12-10 10:24–10:34 Beijing (seven missing, conflict, and already-verified C42158). Recovery index zero is NOT proof all synced. Preserve archives and staff actions; no write/restore of archived records without an explicit decision on that changed state.

## R6–R7 gates
Candidate and test evidence distinct from production deployment. Additive migration requires verified backup and approved release. Do not mark historical recovery or production release complete without true readback. Governance rule in AGENTS.md.
