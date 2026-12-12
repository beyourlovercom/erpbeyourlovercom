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

## Owner-provided original reference update
This supersedes the earlier missing-original/unknown-barcode findings. Original archive and detailed evidence are in the private ERP-Warehouse-Reference library. Do not commit any original labels, exact carton-mark lists or source spreadsheets.
- Actual MorePlus source: 37-page original PDF, 5 SKU PDFs, actual PI/PL and 5 original BTW files. Live readback of matching historical order confirms 37 unique case names, each quantity 1, total 254 units; exact inbound short code and per-SKU short codes agree. Four ERP SKU matches, one remote SKU without exact ERP master; no silent normalization. BTW headers indicate 9.4 SR3; physical print/reopen not claimed.
- Carton: 288x432 pt, independent carton Code128 + QR and common inbound short-code Code128. Verify each page's exact carton identity, inbound number/ordinal and printed SKU/quantity columns; separate from Canada. Fixed observed layout fails closed if future layout differs; source only covers single-SKU carton pages. Mixed-carton official sample remains to be verified.
- SKU: 189x70 pt, Code128 payload equals exact omsSku, text contains SKU and shortCode; skuId and shortCode are not the scan value. Factory blue remains separate 50x30 mm.
- New Python verifier exact SHA256 a8b096b9d6361e10185005afc5dcde26b1b987bf018619fda326a6695c2a5eae. Same source independently tested on original 37 carton pages and 5 SKU PDFs with PDFium + pyzbar at 203/300/600 DPI (126 page-resolution checks). Wrong inbound short code, carton code and quantity rejected. Production-pinned PDFium/ZXing environment exercised on four actually generated SKU previews (12 page-resolution checks). No new label for unmatched master SKU.
- MorePlusSkuLabels selects original bytes when provided; generated SKU compatibility preview is explicitly test-only. Invalid original is rejected, not silently replaced. No carton redraw.
- Existing ShipOut production read-only gateway now has a separately default-off carton document retrieval method; GET identity/warehouse/status before documented POST cartonMark, original bytes preserved. HTTP fake tests only. No live cartonMark invocation (prior tool safety block), no production config changes. The live original API download remains pending.
- M3/M4 still isolated: actual approved frozen ERP US-LA V2, provider create permission/idempotency ledger, live official PDF download, worker integration and physical receipt are not accepted. Preview assembly now separates carton, SKU and blue formats. Do not publish draft or enable production features.
