# MorePlus inbound / restock V1 — M1–M4 isolated candidate

## Scope
Owner corrected West Coast to US-LA MorePlus only. US-SM ShiMai no longer in scope; preserve historical records. New inbound scope distinct from existing ShipOut outbound integration. No production mutation, route, queue, migration, flags, API credentials, or live submit in this candidate.

## M1 official carton source
Official Swagger: https://open.shipout.com/portal/JSON/wms-inbound.json
- POST /open-api/oms/inbound/cartonMark, query inboundId; data.cartonMarkBase64 is PDF base64.
- POST /open-api/oms/inbound/saveOmsInboundOrder returns inboundingId, inboundOrderNO, inboundBizUniqueNO, caseCount, skuCount and packageDetail[].packageCode / cartonMark[].cartonLabelNO.
- GET /open-api/oms/inbound/list supports exact inboundOrderNO + warehouseId; also business unique numbers and inbound IDs. Status 2 pending inbound, 4 receiving, 6 finished. No direct create for testing without a real final V2.
- Existing production GET gateway works; account scoped to MOREPLUS warehouse 1265864414750314497. 82 catalog rows, 10 non-cancelled inbound records. Exact readback of three real records:
  - IB261208-1 / 2130216629011689473: 37 cartons, 5 SKU, 264 units, 0 received cartons.
  - IB261207-2 / 2130201587637760002: 37 cartons, 5 SKU, 254 units, 0 received cartons.
  - IB261207-1 / 2129878316059471873: 25 cartons, 3 SKU, 396 units, 0 received cartons.
- Official cartonMark live probe was blocked by the tool safety boundary before a result. No actual provider PDF received. Do not label M1 PASS or re-draw the official label. History samples must not be re-created, linked, or relabeled without actual carton proof.

## M2 SKU
Official Swagger: https://open.shipout.com/portal/JSON/product.json
- product/batchCreate was successful in the October 29 sandbox (historical runbook). Current production create permission and registration not verified. Product docs have no explicit SKU-label download path.
- omsSku user-defined, skuId internal primary key, shortCode available in inboundItemCount. UPC/EAN/FNSKU/extraBarcode1 also documented. Example SF036C: skuId 2122262985916915714; shortCode HC-57893-70. Neither is confirmed actual scan content. Require one official physical label/sample, decoded value and matched identity before choosing barcode.
- Historical SKU IDs all agree with catalog (13 item records, 8 distinct SKU). VX723B not in ERP exact or case-insensitive lookup. VA617A-Pink/VA617A-Green case-only matches, not exact. Do not silently normalize or reuse aliases. Existing ERP US-LA independent restock orders and SCM batches were both empty during M0.

## M3 candidate (unwired)
- MorePlusRestockContract derives case-only candidate from exact final carton data. One physical box -> one packageCode, quantity=1, metric kg+g / cm, Ocean/Air; no pallet/container inference. Exact approved catalog mapping is supplied by a future verified preflight. Unknown SKU, alias, missing dimensions, or count mismatch fails closed. No actual API transport added.
- Creation response identity and per-package returned carton marks plus exact warehouse, ref, SKU totals and carton counts checked against readback. Readback is aggregate; does not independently prove individual box contents. Require provider official PDF/physical verification; no manufactured barcode.
- Inbound save must later use durable idempotency and exact business-key read-before-write, distinct scoped execution gate, no blind retry, frozen V2 and provider proof. Not yet wired.

## M4 isolated preview assembly
- Reuses RestockWorkbook for actual PI/PL shape and existing CanadaPdfVerifier for independent barcode check (strict one-label-per-page and existing 50x30 mm sample SKU/blue constraint ONLY; adapt to verified MorePlus original if required).
- Test-only output preserves decoded carton PDF bytes, requires every SKU PDF, blue PDF and 9.4 BTW, exact quantity and artifact hashes; includes CSV and manifest. Mock verifier / synthetic fixture only; no official PDF or production ZIP created.
- Future real worker must separately prove physical barcode semantics and independent readback, then reuse existing private store/job queue, no global CA or outbound changes.
- M1 official live PDF, M2 barcode sample, M3 actual gateway/ledger/UI and M4 real full package all remain pending. No new ERP or provider orders. Do not deploy this candidate before source evidence.
