# BYL Exmail R1–R5 acceptance

Approved UI baseline: interactive V1.6. This package is an isolated candidate, not production activation or evidence that a real email was sent.

## Identity and storage contract

- Distinguish ERP employee identity, entry slug, canonical mailbox key and private provider credentials.
- Canonical sources: `andy`, `hiko`, `pr`, `support`, `newsletter`. ERP entries `vita` and `greta` resolve to `support`. Greta's login label must not grant Andy inbox access.
- The existing ERP account authority controls entry grants. Admin assignment, change, and revoke must apply to both rendered pages and direct endpoints. Denied requests must never reach 007.
- Each canonical mailbox has one archived store, one source owner, and one cursor per folder, with UIDVALIDITY and UID. Different entry names must not create duplicate stores, retries, jobs or provider authentication.
- Public access to ERP endpoints does not imply connectivity to 007. Disabled, missing and unauthorized paths must remain fail-closed; never fall back to a different mailbox or old pilot.
- Preserve the legacy mail workspace (including its credentials, archived messages, cursor and existing permissions) until separately verified cutover.

## Ordered acceptance

| Gate | Verify | Pass evidence |
|---|---|---|
| R1 display | Plain examples retain literal entities; recognized legacy entities become spaces/quote prefixes; HTML source remains inert; overflow read is bounded. | Pinned #1226 tests and CI; no replacement of archived raw messages or forced resync. |
| R2 identity | Existing staff can be selected by authorized administrator only; repeated binding does not duplicate; revoke closes view and endpoint. Denied requests cannot fetch a canonical source. | Isolated ERP HTTP tests, including Vita/Greta aliases and Andy isolation. |
| R3 archive | Five canonical temp stores; two Support entry requests with same UID see one message; no Andy cursor movement; restart preserves UID and quarantine refuses unsafe restore. | Worker fixtures and an independent per-store encrypted restore test. No live SCM changes from the offline candidate. |
| R4 user workbench | Fixed desktop shell, independently scrolling list and body; preserve positions across selection, fullscreen and Escape; compact toolbar, real read/unread if authoritative (unknown is neutral); quoted text collapses and sends no original images/files. | Native Vue browser checks; existing send, forward and attachment scope tests. |
| R5 pilot | Verify 007 ACL and exclusive ownership, restore into isolated roots, exact mapping and independent authorization. Use approved Support IMAP credentials/config only after gate, same content through Support/Vita/Greta. | Three authorized routes show same read-only synthetic or approved real receipt; denied routes disclose nothing; no duplicate fetch/store. |
| R5 expansion | Remaining four canonical origins: separate authorized credentials, watermark, restart/dedup, confirmed recoverability. | Per-mailbox counts and checks without logging message bodies or credentials. |

## Production hold and rollback

Real read/write actions, SMTP test recipient and content, per-source 007 backup and activation, production release and historical replay are not proven by fixture tests. Verify each with separate authorized evidence. Start Support with bounded recent history before larger history import; estimate volume from authorized metadata, not by guessing. External sends or provider flags are not part of the offline pilot; no IMAP STORE in current candidate. Keep 10 MiB per-message cap; abnormal messages are tracked separately and are never counted as successful imports. Stop on canonical mapping change, cross-source leakage, storage/permission failure, or uncertain sending. Restore only into a quarantine directory unless independently validated; rollback hides/disables the new routes and service activation without deleting originals or re-sending.
