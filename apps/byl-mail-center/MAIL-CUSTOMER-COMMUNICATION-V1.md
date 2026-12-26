# Mail Center Customer Communication V1.0 — stacked candidate

Requires #1326 (RFC conversation V1.0) first; independently review this increment against 15684d6a41393d5837b1738fb81cf06a5528e5d4. Do not merge the stack ahead of #1326. No production data, keys, archived bodies, mail send or read-mark changes in this candidate.

## R5 — customer identity
- Visible reader tabs distinguish an exact RFC reply chain and the longitudinal customer communication view. The latter is available directly from a selected current archive message or an accepted Vita sent job without prior search.
- The exact full address originates from RFC From (inbox) or To (sent, excluding the mailbox's own identity). Preserve local-part case; only domain is normalized. Multiple valid addresses require explicit selection. Do not use subject, same domain, name, CC, BCC or order as customer identities. Never join different mailboxes or grants. The existing scope and current UIDVALIDITY apply on each provider read.
- This is a view, not a merge of native threads. Display chronology, subject, direction, per-message attachments, order badges; latest expands, older cards fold. The selected original message remains the reply target unless an explicit incoming-card reply is chosen. No bulk read-mark, send or forward on expansion.
- Read-only bounded current archive: at most 1,000 current rows, 64 MiB uncached MIME and 8 s scan deadline. A bounded scan includes the validated anchor and observed results only; explicitly reports incomplete coverage. Never fetch past history from Tencent. Scoped HMAC-only metadata cache expires after 180 s. Sender receipts are a bounded current recent feed, not historical completeness.

## R6 — accepted outgoing evidence
- Only the existing authorized Vita SMTP-accepted job with actual visible To address and acceptance time enters the view. Pending, ambiguous, failed and BCC jobs are not promoted. Archived sent copies are deduplicated by exact known receipt Message-ID when the scan proves uniqueness; incomplete coverage does not pretend to prove that uniqueness. No guessed delivery or order linkage.
- An archived sent card and its accepted receipt share a single visual result. Original order linkage needs the exact accepted receipt's verified source and an existing authorized business link. A newly composed job is not assumed to be attached to an order.

## R7 — business context
- Order filtering uses existing authorized order links, not extracted numbers. Show related search/order/ticket messages separately from customer identity; expanding those cards stays in the same reader and does not alter read state.
- Owner's example order search yielded three current visible incoming messages, three distinct native thread IDs and two exact customer From identities with counts 2 and 1. Do not collapse all three as one identity. The customer's matching two can be seen in their customer view; the other remains related and independently viewable. This is an aggregate read-only preflight, not a live new-route test. No real content or addresses extracted for public evidence.
- Current #1324 unread session, selected mail, draft and isolated operation controls unchanged. Existing shared authorization remains enforced. Feature requires both BYL_MAIL_CONVERSATION_ENABLED and BYL_MAIL_CUSTOMER_COMMUNICATION_ENABLED, false by default.

## R8 — one joint release, separately approved
1. Verify exact GitHub main, current ERP runtime and both 007 source hashes. Merge #1326 first, then the reviewed stacked increment after exact CI. Preserve other intervening main changes. Use candidate generator only on known exact bases; any mismatch stops deployment and requires re-audit.
2. Stage only mailbox_workspace.py and service_api.py for each exact actual Support/generic reader variant. Both candidates tested on 007 using synthetic isolated data; no schema, credentials, config, or live archive copied. A controlled approved reload of only BYLSupportMailbox and BYLMailCenter when idle is unavoidable for Python module changes. Do not touch Vita send ingress, restart host, or interrupt in-flight tasks. Verify old signed search, new read-only search, ACL, missing/ambiguous and multi-address cases before enabling ERP features.
3. Incremental ERP production source/assets release retains existing overlays, runtime config and old hashed assets. Enable flags only after both reader checks. Read-only route and existing example membership tests; no actual send, manual resend, read-state mark or historical sync. Validate old unread view and permission controls.
4. Rollback flags off first; revert ERP pointer/assets and exact changed reader files with controlled reader reload when required. Preserve archives, receipts, original files, history-sync=false and existing releases. No schema migration or database rollback needed.

## Final local candidate validation
- US Mac PHP 60 tests / 1,194 assertions; Vue 97 tests across 13 files; Python 142 collected (138 passed, 4 platform skips); typecheck/build pass.
- Browser actual components both conversation and customer modes at 1440 and 390 pixels passed (synthetic content). Screenshot paths: evidence/customer-communication-v1/Mail-Customer-Communication-V1-{Desktop,Mobile}.png.
- Effective engineering estimate R5–R7: 6–10 hours, R8 release and acceptance 1–2 hours; approval and CI waiting excluded.
