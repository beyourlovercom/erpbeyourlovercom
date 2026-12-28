# Mail Center Gmail UX V2.0.1 — G1–G4

Frozen UX reference: Andy-approved V2.0.1 Order Matching HTML, 2026-12-28. This change reuses the existing authorized mailbox reader, RFC conversation, exact customer history, order links, quote, signature, rich editor and send operation; no new mail store or sync.

- G1: reply and forward at reader bottom (single slot), compact recipient line, click to edit or collapse, minimize/resume without remounting editor, expand within viewport. No duplicate compose instance. Navigation inside reader is fenced while composing; explicit discard confirmation for nonempty draft. New-mail dialog stays unchanged.
- G2: oldest-to-newest conversation cards, latest expanded automatically; previous cards collapsed/lazy, earlier pagination above timeline, existing authorized per-card reply/forward. Ordinary mail Reply All requires bounded authoritative raw To/Cc from a mailbox-authorized message-detail read, excludes current sender/recipient and deduplicates. Bcc never returned; malformed/ambiguous headers suppress it. Vita/Greta single-target sending rules remain unchanged. No duplicate original body in conversation mode.
- G3: original draft, original operation key, explicit confirm/send, failure/uncertain receipts and unread session rules unchanged. Rich editor, signatures, attachments, CID and folded quote retained. Generic uncertainty is not converted to a fresh attempt. No browser persistence of raw email/attachment bytes.
- G4: additional recommend operation on existing authorized message-order endpoint. Source email/subject/text are read by signed mailbox service, never supplied by browser; match exact numeric segment and exact customer/address email in the existing parent order scope, exclude existing links, cap 20. Multiple candidates are never selected automatically. Manual search expanded by default; user checkbox+save required. No new scope or auto-link. Advisory matching is not proof of sender authenticity. Greta alias does not have existing order/conversation API or multiple recipients: intentionally no new permission, retains single authorized message and compact reply only.

## Acceptance

US Mac independent worktree; no historical sync, real send, real order links, live database or permission changes.
- Actual desktop/mobile Chromium entry through MailWorkspace: order panel recommendation/checkbox (no write), default manual search open, Reply All excludes self and original sender, compact recipient, shrink/expand retains exact draft, rich formatting and clipboard CID/drop attachments, exact same confirmation and mock payload.
- Conversation 1440/390 chronology/lazy body and exact selected reply. Existing account Vue suite and targeted PHP/Python regression.
- Separate #1332 generic inline feature already live; this change does not enable special-channel attachment capability from #1337.
- Live Gmail/Foxmail delivery remains unverified; do not use real sends for acceptance.

## Release gate

Wait for independent signature/rich-source repair to finish and rebase this candidate on latest main; preserve its exact source. For Reply All, stage and hash-check actual generic 007 source, patch only message-detail additive import/call plus mail_reply_target helper; do not replace whole protocol or unrelated production overlays. Generic capability can remain absent until actual detail returns trusted lists. Verify signed authorized fixture and private service/no new writes before cumulative ERP release. Only individual necessary service reload after backup/staged validation; no device or Chrome restart. Rollback exact files and current ERP pointer, preserving other cumulative releases. No merge or production switch until parent release coordination.
