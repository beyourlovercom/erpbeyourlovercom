# ERP Mail Center V1.3 — Evidence-based status icons

## Scope
Vita's existing Support mail workspace only for new tracked actions, while attachment icon is corrected in the shared component. Read/unread remains the existing mailbox-scoped explicit read marks; no sender change, no historical mail rewrite. Other mailbox ACLs and Ticket OS gates unchanged.

- ✉/▱: actual read projection; 📎: actual MIME attachment count.
- ↩/↪: exact authorized original mail ID, actor, mailbox, action kind and signed SMTP accepted receipt with explicit accepted_at. Never infer from subject, From, or Sent archive. Existing historical jobs without proven associations remain unknown. A fresh queued/submitted job establishes binding; accepted replay without binding is not backfilled.
- ◷/!: tracked pending/uncertain/failed job; accepted receipt is never downgraded. Multiple actions can coexist.
- ★: per-actor persisted star, exact signed mailbox source read before change. ▣: actual active and actor-viewable Ticket OS links.
- All selected status filters apply before archive paging using the existing signed read search. Attachment filtering uses real MIME projection; bounded timeout errors, never partial fake counts. Active filter total is service-returned. No automatic resend. Bulk read is explicit and signed batch authorizes only actual received IDs; skips sent/unknown IDs.

## Release order (do not release without approval)
1. CI (ERP + Mail Center isolated contract including Windows candidate) must pass. Verify production baseline / config snapshot, backup private read worker code and ERP previous release. No production data export with message content.
2. Deploy only service_api.py and mailbox_workspace.py (optional new search fields, backward-compatible) to the actual 007 Support archive read worker matching running path. No changes to sender process or SMTP settings. Graceful controlled reload of service only; do not restart devices or Chrome. Validate old read path plus new signed search include_ids + has_attachments with real authorized Vita; no email sends.
3. Apply additive migration creating mail_center_action_receipts, mail_center_action_intents, mail_center_stars. Existing tables untouched. Keep prior data and schema in rollback; never delete observed evidence.
4. Candidate ERP exact merged main (preserve production env/cache, local build verified). Atomic switch; health, login, asset hash, authenticated Vita inbox/status filters, stars/read checks with a synthetic isolated fixture or user approval, actual existing receipts read only. Other accounts cannot probe Vita status. No real test mail / no historic replay.
5. UAT: user sends an actual normal operational reply; status remains pending until signed accepted; then only its original receives ↩; if a real forward occurs, same for ↪. Until that event, label end-to-end live send evidence pending, not PASS. Rollback UI/ERP code and prior compatible private worker; additive DB rows preserved.

