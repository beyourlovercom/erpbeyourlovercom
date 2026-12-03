# ERP1 B2B Pricing Center V1 — B1–B5

Owner-authorized scope: product standard price, dealer company and quote, independent approval, restricted sharing, Chunyi/other partner reference price. ERP1 only. B6 orders/B7 finance excluded.

## Contracts
- B2B adds one primary menu and four children. Canonical product, company, partner, warehouse availability records reused; no duplicated product or inventory store.
- Standard MSRP/wholesale/distributor prices in USD. Dealer/partner prices independently approved. A pending revision cannot change the published version. Submitter cannot approve own revision. Audit captures actor and review reason.
- B2B staff manage own company quotes; administrator reviews; operations can maintain partner books and read approved distributor reference, not the full internal standard book.
- Partner fees are versioned quotation metadata: operation cost internal, estimated freight, four dropshipping tiers, promotion, month. No finance settlement writes. Inventory visibility is opt-in by warehouse; unknown remains unknown.
- Share bearer tokens are hashed at rest, scoped to one approved book, expire after 30 days, rotate/revoke. Anyone who possesses the URL may view that book until expiry/revocation. No public indexing, no customer login in V1. Token fragment avoids including the secret in the request URL; data fetched via POST.
- Import previews XLS/XLSX price columns and maps existing SKU only; duplicate and unmatched rows require intervention. No original workbook copied to Git. Source image/package artwork and formatted Excel/PDF exports are not implemented.

## Evidence, 2026-12-03
- Base main 177e4564. Independent worktree. Existing Amazon FBM PR #1034 remains separate; integration of the order-header entry with that branch must be checked before release.
- PHP focused tests: 52 passed, 860 assertions. New B2B menu baseline: 2 passed, 9 assertions. Full historical menu baseline has pre-existing unrelated mismatches (including accounting-loss slug, carrier label, marketing entry); not silently altered.
- Typecheck and build PASS. Real Chromium disposable SQLite: standard-review, partner-reference, partner-share-revoke, dealer-create, quote-review, dealer-share, price-isolation PASS. Hash-only token navigation bug repaired and rerun successfully.
- Local owner review: synthetic data only, US Mac mini loopback, 60-minute temporary session. No production price or account changes. Owner acceptance not yet recorded.
- Both uploaded private price sheets need exact-file import preview and verification against the actual ERP SKU catalog; generated XLS/XLSX fixture tests are not evidence of real-price migration. No production price publication authorized or performed.
- Hosted SQLite/Chromium and MySQL checks requested by dedicated workflow. Release remains gated by CI, owner UAT, source-file reconciliation, and controlled ERP1 release.

## Owner-approved dealer catalogue visual upgrade
- Dedicated per-book /b2b/share/{24-hex public identifier}#secret links. Secret stays in fragment; data and image POST verify authorization and exact path identifier. Legacy shared fragment route retained; rotate/revoke remains supported.
- Responsive English branded catalogue, real ERP product images, four approved price tiers when explicitly enabled, dealer-specific MOQ and approved ordering terms, filters, pagination, print current page. No internal costs or cross-dealer rows. Terms and standard tier snapshots are submitted and approved with the dealer revision; missing terms remain unconfirmed.
- Real ERP product-media audit: 43 matched original-price SKUs checked read-only; eight eligible local images, 35 missing eligible media. Direct official home/banner requests returned HTTP 445 on both Macs; use original CSS banner and authorized ERP image montage for now, not unverified website artwork.
- 53 PHP tests/899 assertions PASS, frontend typecheck/build PASS, updated synthetic Chrome workflow PASS. Separate disposable browser visual UAT with eight real product images, synthetic commercial values, two unique dealer links, mismatched identifier rejected, search and mobile layout PASS. No actual commercial approval, production writes or production sharing. Real photos and credentials excluded from Git.

## Per-customer shared catalogue editor
- Customer-specific quote list with search, publication/review/link status, open/manage and return to all customers. Independent SKU search/add/remove, selected-SKU filter, published rules readback and direct rule edit entry.
- Per-dealer price definitions (MSRP, Wholesale, Distributor, Your Price), MOQ and commercial notes saved in the same independently approved version; blank definitions use standard explanatory copy. Existing authorization and external vertical layout preserved. No new DB schema or B6/B7 expansion.
- PHP 53 tests/899 assertions PASS, typecheck/build PASS. Disposable Chrome UAT verified two dealers with distinct terms and prices; add SKU and revise A rules, existing link updates only after approval, B remains unchanged, rejected SKU removal retains published list. No production writes or commercial approval. Latest Owner UAT uses synthetic products/prices, loopback-only.

## Dealer list and existing share shortcuts
- Dealer/quote lists now have one Add Dealer dialog (select an existing company or create company plus price book atomically), direct SKU/rule editing, view and copy existing share. New encrypted token recovery column, access limited to existing share-management permission and current company scope; no tokens returned in list, no rotation/expiry extension on read, no plaintext token stored. Old digest-only links remain valid but cannot be recovered; explicit rotation only. Existing 30-day validity and independent approval retained.
- 54 PHP tests / 922 assertions PASS, typecheck/build PASS. Disposable Chrome regression PASS including two dealer creation flows, existing-link copy/readback and popup, direct rule/SKU edit, approval and rejected edits. Owner preview loopback only. No production changes.

## Frozen joint release candidate
- Combined latest main 5997b2f6 (includes PR #1042 domestic tax ID), #1034 head 9d10d5dc and #1041 head 20888ca9. One Orders Index conflict resolved by keeping both Amazon transfer/default partner props and cooperation pricing entry. No feature additions.
- Joint PHP: 102 tests, 1815 assertions; typecheck/build PASS; isolated Chrome Amazon synthetic import and DEV shipment export PASS, including visible cooperation pricing entry; full B2B browser regression PASS. Hosted workflow adds the joint Amazon preflight to the exact combined candidate.
- PR #1041 carries both branches in ancestry, use merge-commit strategy after final gates so #1034 is included without a second overlapping merge. Owner human UAT still not recorded; request to proceed is not evidence of human PASS. Dev uses synthetic data only. Production currently on #1042; no production changes, no actual price approvals. Amazon FBM adapter remains local/testing only with explicit flag; actual seller template compatibility remains unverified.

## Final owner-approved share expiry adjustment
- New links default to permanent (NULL expiry with a valid digest). Authorized staff may select 7/30/90/365 days, custom inclusive Beijing calendar date, or permanent. Existing finite expiry is preserved until explicitly changed. Custom date limited to 2037-12-31 by current MySQL TIMESTAMP representation; no schema change.
- Expiry updates lock the same price book, preserve token digest and encrypted recovery ciphertext, published revision and customer scope, and audit previous/new expiry. Expired but non-revoked links may be restored after explicit UI confirmation; revoked links cannot be restored by expiry update. Data and image endpoints enforce expiry, including exact boundary. Existing read/copy still does not rotate or extend the link.
- Joint PHP 103 tests / 1865 assertions PASS, including all presets, invalid dates, permission, expiration boundary, permanent future access, image gating, token identity and revocation. Frontend typecheck/build PASS. Disposable Chrome full B2B workflow PASS with list expiry edit 7 days and back to permanent, exact original URL preserved. Synthetic owner UAT only; no production writes. Existing joint Amazon gate unchanged.
