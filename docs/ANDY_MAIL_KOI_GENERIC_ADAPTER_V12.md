# Andy Mail native generic adapter V1.2 (candidate, not production enabled)

This is a separate extension of the approved Koi native interface. It does not replace the existing ERP/007 mailbox workspace, add a transport queue, or change existing role authorization. The native generic path is default-off (ANDY_MAIL_NATIVE_GENERIC_SEND_ENABLED=false). Both the exact existing mailbox read/send grant and a live signed operation-receipt capability marker are required; Support is excluded. No second IMAP/SMTP worker, credential, mailbox database, or new source of truth.

## Scope and role matrix

- Generic personal mailbox with existing read+send+enabled authorization: eligible only after the feature is explicitly enabled and the canonical provider marker exists. Exact actor and mailbox authorization is independently verified in ERP and 007. Generic To/CC/BCC and canonical signature are the already-existing workspace compose capabilities; source Reply-To/Reply-All eligibility is validated.
- Vita Support transport: unchanged, original single recipient and no attachment, CC/BCC, or sender authority extension. Native generic marker cannot enable Support.
- Greta: delegated Andy read remains read-only; original legacy alias compose remains available where authorized. **Not migrated**. Existing runtime alias compose returns a job ID, but lost POST recovery has no exact operation-key lookup. Existing same-content dedup within 900 seconds returns an older job without persisting the new key. A future additive mapping and signed receipt route must be implemented in the authoritative alias source, preserving alias-visible original eligibility and plaintext/no attachments/CC/BCC. No replay/fuzzy sent matching. The relevant installed Greta sources are not currently tracked in main; obtain an approved tracked baseline before this extension.
- Other users: no new grant or sender identity. Old canonical legacy compose remains available only according to its own authorization. No actual mail submitted in this work package.

## Canonical receipts and encrypted attachments

The existing generic workspace outbox owns acceptance and queue execution. A new signed metadata-only list/exact lookup exposes operation id, state and genuine atomic provider acceptance time; no recipient, payload, or content. An absent/ambiguous/invalid acceptance timestamp stays uncertain. A POST outcome unknown is recovered by exact signed GET, never resubmitted. Generic archive linkage remains unverified, not inferred from subject or recipient. No second queue.

Koi uses the existing encrypted native drafts with deterministic actor-scoped access, bounded 8 files/5 MiB aggregate, 32 MiB aggregate sealed drafts per actor, metadata-only projections, and exact signed same-actor draft inline preview. Paste supports validated raster PNG/JPEG/GIF, with stable CID rather than data URL in persisted HTML. Existing signature checkbox delegates actual approved signature treatment to canonical transport. Body/recipient/draft/attachment fingerprints gate dispatch. File drop, compact paperclip, paste and draft restoration use native components.

## Validation

Actual isolated synthetic provider/PHP/Chrome only. Desktop and mobile: paperclip file + pasted PNG, exact saved draft restoration and authorized CID GET, no attachment bytes in draft listing, no JS errors, no external HTTP, no horizontal overflow. Desktop synthetic drag/drop, signature settings open/close, submit exactly once and readback genuine simulated acceptance; no SMTP connection or real mail. Targeted PHP tests explicitly verify default-off, exact read/send permission, Support rejection, missing capability, actor/draft isolation and loss recovery without duplicate enqueue. Provider tests verify exact operation readback, signed scope and timestamp; see provider manifest. Production sender, actual receipt archive, full Greta alias migration, and real signature send are not verified.

## Release gates (not performed)

1. Review/merge this separate candidate only after base parity #1365 is safely current. Confirm fresh exact CI.
2. Review existing 007 runtime source/overlays; transplant only audited provider receipt hunks, preserving all installed ordinary and Greta overlays, actor permissions, encryption and queue state. Verify signed exact read-only marker and 403 boundaries. No duplicate source/sync; rolling deployment of 007 service only with explicit authorization and backup/rollback.
3. ERP release default off; native compiled assets and exact latest main. For generic-only large encrypted uploads, verify mail-only Nginx request cap 8 MiB, PHP post_max_size >=8 MiB, existing native JSON bound <=8,000,000. Do not change unrelated ERP routing, cookie behavior, other settings or production traffic without approval.
4. Read-only controlled real role verification: exact existing Andy personal sender scope, Vita still single reply target/no files, Greta delegated Andy read-only, other actor/other mailbox denied. Confirm old legacy functionality; no mail without explicit exact sender/recipient/body authorization.
5. Enable generic feature only with separate owner approval and proven provider marker. Revert feature off on any uncertainty; restore exact prior ERP release/asset routing, remove only new service hunks if necessary after preserving existing queue/receipts. No destructive migration or replay. Existing legacy route stays live through rollback. No additional real email until separately specified.

Remaining Greta work estimate: 2–4 effective hours after authoritative source reconciliation; generic candidate provider rollout and live read-only checks 1–2h plus exact CI and owner authorization. Real outbound acceptance requires explicitly named test approval, not an automatic action.
