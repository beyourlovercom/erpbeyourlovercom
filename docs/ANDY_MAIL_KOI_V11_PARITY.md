# Andy Mail Koi V1.1 — R5–R9 native parity candidate

Base: ERP main b6aa583d50a3ad0496a976c1f580b34f71cedb5f, previous native Koi v0.1.0 (#1362). Preserve approved native desktop four columns, business aside fold beside Snooze, mobile dedicated business pane, and existing canonical mail/ERP/Ticket service. No production writes or real mail during implementation.

## Acceptance / capability matrix

| Capability | Native candidate | Authority / limitation |
|---|---|---|
| Explicit unread navigation | PASS | Native sidebar entry, canonical unread snapshot |
| Fixed unread membership per visit | PASS | Exact opaque IDs; mark read updates state without hiding, later pages retained; re-entry captures fresh visit |
| Read / unread mutations | PASS under existing permission | Reuse MailCenterReadState and Tencent sync intents; read-only actors never gain write |
| Reply / forward / pending / failed / ticket / unknown status badges | PASS | Canonical MailCenterStatus original ID evidence, no subject matching |
| Multi-mailbox pagination | PASS local contract | Bounded deterministic global page merge; individual Greta cursor remains independent |
| RFC thread waterfall | PASS | Exact canonical conversation, source rendered in chronological position, expandable HTML |
| Same-email incoming/outgoing customer history | PASS synthetic | Separate verified customer scope, sole canonical address selected automatically; multiple choices require selection |
| Remote images / original HTML safety | PASS synthetic | Native MailBody inert projection, no automatic remote fetch; security regression |
| 48h encrypted Support hot cache | PASS existing + metadata | Preserve isolated volatile Redis/lease, not a second body store, signed per-actor access verified in native |
| Silent refresh and sync result | PASS synthetic | 180-second visible-tab refresh; explicit original sync API, 202 accepted != complete; uncertain lookup via GET only |
| Existing canonical receipts | PASS | Preserve exact Vita operation fencing, recovery, sent receipt vs archive distinction |
| Forward source + rich original quote | PASS synthetic | Independent encrypted draft kind; forward_source exact, safe table/text quote outside editor schema; attachment/remote images not silently included |
| Rich text, scoped drafts, signature settings | PASS local; live write not performed | Reuse canonical signature targets/revision/preview/save; native signature applies once server-side; no outgoing SMTP during test |
| Generic compact paperclip, arbitrary files, drag/drop | DEFERRED native | Current native has only Vita sender; Vita canonical forbids attachments and CC/BCC. Explicit disabled paperclip/drop; legacy generic available only through existing exact permissions |
| Generic inline raster paste / CID | DEFERRED native | Same role/transport constraint; existing fixed company signature icons are separate, not arbitrary CID. Preserve authorized legacy generic route |
| Shared contacts | PASS synthetic | Existing singleton encrypted table and optimistic revision; no discovered contact harvesting |
| ERP order / ticket association | PRESERVE | Approved separate pane, recommendation/expanded manual search and exact source gates |
| Desktop / mobile four-column behavior | PASS synthetic | Chrome desktop/mobile, no overflow or external network requests; same controls |
| Legacy fallback | PRESERVE | Explicit links only for existing approved generic/alias capability; not a new sender grant |
| Release + real-account acceptance | PENDING separate gate | Root owns merge/deploy, no real new email tests authorized |

## Explicit native role limitations / follow-up

- R4 native Andy personal + Support read and Greta delegated read remain read-only. Vita Support is the only native sender, preserving its existing single recipient and no arbitrary attachment/CC/BCC/CID contract.
- Existing legacy generic sender may offer more where canonical settings say enabled/read/send; native account metadata gives only the already authorized ERP composer URL. Legacy Greta alias authorization is evaluated by its deployed optional overlay. It remains a separate exact identity, never Andy's sender.
- Legacy generic outbox tracked contract currently returns POST job id/status, exact GET id/status, and recent outbox page only id/state. It lacks exact operation-key readback or timestamp; response loss before job id capture cannot be reconciled without canonical extension. R10 separate provider receipt extension + generic/alias adapter, never infer acceptance from latest row. Historical timestamp unknown stays unknown.
- Signature settings in isolated fixture are not fully writable because the actual signature target requires the production-only Vita canonical sender capability; canonical unit tests and native route boundary are used, not a mocked production claim. Real provider/settings validation remains a restricted read-only gate before deployment.

## Evidence

Local PHPUnit 41/41, 1,090 assertions including native identity, role, business, draft, unread, Support triage, contact and 48h hot cache regressions. Native TypeScript check/build passed. Actual isolated Chrome desktop 1440 and mobile iPhone emulation: default customer exact address, RFC 3 originals, same-email distinct other sent record, original HTML tables, forward quote retained, explicit unsupported attachments, 0 JS errors/external requests/overflow, 0 actual sends. Separate browser test: unread mark remains within frozen visit, re-entry excludes it; canonical manual sync mock 202 and shared contacts save/reload passed. Fixture only uses synthetic SQLite, fake signed HTTP and fake sender; no provider SMTP/IMAP. Exact CI is required on PR head before merge.
