# Mail Center: Vita & Greta attachment parity — R0 audit (2026-12-27)

Status: CONDITIONAL / isolated development can start; production NO-GO. Separate from #1332, which intentionally retains today's special-channel attachment permissions. Never send through Andy or Support as a fallback. Preserve actor, sender address, source mailbox, fixed reply recipient, private signed connection, queue identity, signature and quote.

## Verified deployed source boundaries (read-only)

- Vita: dedicated BYLVitaSendIngress with separate keys and sender identity. 007 vita_send.py enqueue accepts cc/bcc/attachments keys, rejects non-empty values of all three, rejects empty text. It calls generic prepare() on only to/subject/body/body_html. Reply worker resolves exact authorized parent and rebuilds intent, so must explicitly preserve only the same validated attachment list. Canonical encrypted HMAC fingerprint with parent already binds any attachment retained in canonical payload. LIMIT=1 MiB. Generic service_api MAX_REQUEST=8 MiB, enough for a bounded 5 MiB file payload + 250KB HTML + 250KB plain. Raise only existing authenticated Vita outbox POST limit; validate aggregate bytes before ERP admission. Keep TLS/private-peer/nonce/recipient rules.
- Vita status list fetches 20 complete sealed records, decrypting all for subject/to/format. Existing receipt evidence ≤200 rows is metadata only. New list must not inflate into large file reads; preserve exact evidence and operation recovery. Accepted detail returns HTML bounded 250KB, so CID preview needs separate bounded image projection; no file bytes in status/list. MailCenterStatus::admit remains duplicate gate. Downstream error after local claim must be reconciled, not automatically retried.
- Greta: private generic worker's separate greta_compose.py and distinct actor/credential revision guard; strict input sets reject attachments including reply intent. Request hash includes all admitted fields; encrypted queue fingerprint already uses prepare(). Preserve erp_signature compatibility and fixed authorized reply recipient. Add only attachments to approved compose/reply sets with bounded validation, not cc/bcc/Andy sending. Existing workspace_greta_outbox identity and retry rules remain. Accepted-list fetchall loads 50 encrypted BLOBs inside a transaction. Generic alias production PHP controller GretaAliasController.php is an overlay outside main; explicit compose fields/response/identity/page prop need narrow reviewed patch, not replacement of read-only GretaAndyReadController.
- Source hashes: Vita send BE886064C452EE63B8F4F127959094B2F790D1B3302AB31912306A7C73F2E3BE; Greta compose 0F075D98B259F3460ED8250AA1D6E139BFD76288315F2229C0B78AEEA6963338. Both deployed generic and Vita prepare/envelope exact region SHA-256 ef421d6f79522d5b10ef92379b909b070334bd9a81bacd421c9bcafd7a3a7314; both validator SHA-256 ad34745a62627a88724d95b7cc8e4d2a628f40647171548f8366a3d6863fe0fe. Use #1332 surgical core patches, not whole-file copies.

## Measured synthetic proof of lightweight receipt summaries

50 synthetic records each with raw 5 MiB file (base64 encrypted canonical payload); US Mac SQLite+AES-GCM, no production user data/network. Probe: ops/evidence/synthetic_attachment_metadata_probe.py.

| Path | Count | Bytes read | Wall time |
|---|---:|---:|---:|
| Vita-like whole BLOB list | 20 | 139,813,520 | 0.196s |
| Lightweight encrypted metadata | 20 | 2,280 | 0.026s |
| Greta-like whole BLOB list | 50 | 349,533,800 | 0.4895s |
| Lightweight encrypted metadata | 50 | 5,700 | 0.069s |

Peak process RSS 491,716,608 bytes (~469 MiB). Isolated synthetic estimate, not runtime benchmark on 007. Shows why enabling without bounded receipt projection undermines Fast Mode. No extra permanent service needed.

## Minimal implementation, proposed effective hours

| Phase | Scope | Hours |
|---|---|---:|
| R1 | Reuse #1332 surgical core; exact stage copies of deployed Vita/Greta overlays; separate attachment entitlement flags, shared ERP aggregate validation and pre-admission error | 2–3 |
| R2 | Encrypted lightweight metadata per job; same transaction, separate AAD, no plaintext customer fields or copied attachments/body; bounded old body fallback or verified lazy metadata. Keep receipt state table, dedup and identity unchanged. Stage-only schema and recovery tests | 3–5 |
| R3 | Scoped Vita POST limit≤8 MiB, both enqueue/parent-rebind carry same attachments, worker canonical fingerprint. Greta strict schema and legacy/ERP signatures; signed controller overlay and UI reuse | 3–5 |
| R4 | Authorized sent detail only: safe MIME CID projection (512KiB each/1MiB aggregate) and ordinary attachment downloads by authorized exact job/part if needed; no unbounded base64 in list/receipt | 2–4 |
| R5 | Isolated full-route fake SMTP, same-key concurrency, changed bytes conflict, reply ACL/recipient revocation, interrupted DATA no resend, 20/50 worst-size metadata, old jobs/legacy text/signature/quote, mobile/desktop, separate 007 resource and rollback drill | 3–5 |

Total 13–22 effective human-hours for both specialized channels, excluding production approval and rollout wait. R2 is significant data lifecycle addition: bounded encrypted summary keyed to existing job, no new mail data source or retention expansion by default; explicitly plan queue growth from original attachment bodies and documented recovery/quota. Flags disabled until worker capability version/tests pass; not a user/product whitelist.

## Acceptance / publication gate

- No new sender/recipient authority; same role, source mailbox, actor and private signer verification. No cross-user job bytes, stale permissions, user-supplied sender.
- Attachment 8 items / 5 MiB aggregate, one CID reference per validated raster item, no remote/data body source, HTML/plain caps, MIME 10MiB. Reject oversized input pre-admission when possible.
- Fake SMTP one DATA per unique admitted operation, correct From/Reply-To, References, plain alternative, regular attachments and inline related MIME; duplicate/recovery doesn't resend.
- Preserve successful receipts and metadata, accepted detail preview within safe projection; if larger images unsupported in reader, explicit reason and retain text/receipt. Rollback: disable new UI/admission first, reconcile exact CID jobs, preserve upgraded worker until terminal status; no deleting queue/unknown re-send.
- Gate on runtime overlay hashes, private API configuration, isolated version parity, 007 resource/response measurements and separate authorization. No production changes, sender actions, mail content reads or service restart during audit.
