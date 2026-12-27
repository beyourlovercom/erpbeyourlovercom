# Andy Analytics OS V1.3 — ERP entry (owner-approved UI)
Owner request 2026-12-27: Marketing → 分析系统 → /ana; the standalone page has a bottom 返回 ERP link. Existing /marketing/traffic is unchanged.

## Scope
- The entry is an independent HTML document (not an Inertia keep-alive tab). It reuses the verified visual reference with 19 original Umami navigation labels and 12 Andy extension/operations sections. Returning to /marketing uses ordinary same-origin navigation.
- The menu extension is appended in the existing permission-aware navigation projector, as a separately authorized runtime extension; the historical frozen menu catalog and other entries are untouched. The direct marketing overview button and server endpoint independently enforce active internal marketing.view. Dealer/external accounts are denied.
- The production shell is intentionally **data disconnected**. No demo metrics, order/conversion numbers, customer/event data, credentials, or localhost links. All missing aggregates show —; other sites remain disabled until explicit site-level access. CSP allows only the exact script hash, no external requests; private no-store and noindex. Replays remain disabled.
- Original owner-approved design HTML SHA256 858072f6f22ab3bd4e8195601b209ce010f48d633f3f7a0f3c35e28cdadb7934 (007 candidate archive). The independent Umami 3.5.1 instance and original real 19 navigation pages continue unchanged; this shell retains layout/navigation, not a replacement implementation of Umami algorithms or proof of live native functionality.

## Next integration
Secure private, read-only site-scoped Result API from 007; use existing Umami adapters and authoritative ERP/Woo receipts, cache bounded aggregates only. No raw behavior in ERP. Until service authentication, site ACL, freshness, data reconciliation and separate production collection acceptance pass, remain data-disconnected. No production port, service restart, tracking, GTM, Woo or DB changes in this PR; 72-hour pre.2 observation continues.

## Candidate evidence
PHP 25 tests / 460 assertions; 2 dedicated / 37 assertions. Vue shell 58 existing tests + 1 new standalone-navigation test, typecheck and full production build pass. Browser exact CSP fixture (same HTML): 31 views, 1440/390, no horizontal overflow or JS error, return ERP, no external requests. This is isolated, not actual production authentication or live data connection.
