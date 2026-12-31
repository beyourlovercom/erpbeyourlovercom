# ERP Tracking Ready V1 — default-off candidate

## Owner-approved behavior
- Marketing → Website Emails → ERP Automatic Emails → Tracking Ready. Separate template/immutable revisions, preview and receipt ledger; sender shipping@beyourlover.com, Reply-To support@beyourlover.com. Default OFF; the deploy does not activate a provider, send, or backfill.
- Scope: customer and influencer fulfillment, each actual distinct package once; first committed authoritative tracking acquisition. Dedicated manual real tracking field saved by staff, actual physical confirmation with first tracking, or verified provider stage (Speeda, Canada, NY, DE, MorePlus). Generic draft, old labels, import/history, duplicate or correction are not notification events. US-SM and Amazon manual tracking use the same approved overseas flow.
- A tracking number does not imply physical handoff. Neutral template says tracking is ready. Only current package items, source English name/SKU; if no verified English name, exact SKU instead of fabricated translation. No prices, addresses, photos, marketing or product details in subject.
- Domestic factory or domestic route always https://t.17track.net/en#nums= plus URL-encoded exact number; overseas known canonical official defaults shared with ERP grid, unknown carrier safe universal fallback.

## Invariants and failure recovery
- Existing immutable audit transaction captures event epoch, exact package/recipient+content fingerprint (HMAC, no raw address/email in task ledger), template revision and skip reason. A failed shipment transaction cannot create a notification. Ledger materializes only exact enabled epoch, never old order rows; durable audit/event and package/shipment keys prevent replay/correction or second notification.
- Re-read order/physical package, recipient, cancellation/refund/archival state and immutable template before claim. Changed or invalid data skips. Never blocks logistics or calls a warehouse provider.
- ERP waits pending until the independent 007 provider has capacity; a serialized short in-flight window prevents bulk queue expiry. Scheduler ten-second check only while separately configured enabled; no production scheduler added by local UAT. Provider signed status only for ambiguous results; no blind resend, accepted means SMTP server acceptance, not delivery.
- Disabling prevents new claims/cancels pending; a currently accepted/in-flight operation cannot be unsent. Review the exact provider receipt for any sending/uncertain operation; do not purge history.
- Restoring prior release does not drop new tables or reset mail receipts. Turn off ERP and dedicated transport service gates first; preserve audit/ledger, private spool, and immutable exact receipt. No change to manual Koi/Vita/Support services.

## Release / activation separation
1. Isolated source, SQLite and MySQL CI, actual Chrome route admin/marketing permissions; default-off ERP release, migration creates three independent tables only. Existing Woo/aftership state unchanged; verify zero historical tasks and no send.
2. Verify exact real shipping alias in existing Tencent account and least-privilege independent service identity/private TLS lane; provision only with approved access, no credential export or manual mailbox credential reuse without approval. Provider docs: apps/byl-mail-center/SHIPPING-NOTIFICATION-PRIVATE-TRANSPORT.md.
3. Read-only duplicate audit: actual Woo customer-completed template enabled and AfterShip plugin active; remote AfterShip first notification policy not established. Do not disable unrelated purchase/processing/completed/last-mile emails. Determine whether first tracking notification is duplicated; authorize only exact suppression if needed.
4. Separately approved single internal test to explicit verified recipient, exact revised message; verify SMTP accept + inbox original and link. No customer sample/test until that passes. Then explicit activation on new epoch, monitor volume and unknowns, never history replay.

## Public help copy candidate (not edited)
- /track-your-order/: first tracking email now arrives from shipping@beyourlover.com, subject starts “Your package tracking is ready”. Click Track your package, or use the existing order lookup. Keep support@ for assistance and other order emails.
- /docs/shipping/how-to-track-my-order/: search inbox/spam for shipping@ and subject; use Track your package directly; account lookup remains fallback. Keep existing support instructions. Distinguish tracking-ready from carrier handoff and do not promise unverified delivery-stage notifications.
