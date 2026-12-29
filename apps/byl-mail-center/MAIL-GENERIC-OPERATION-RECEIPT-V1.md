# Generic Mail Center operation-key receipt readback V1

Candidate only. No provider deployment, new transport, second queue, retry, or live send.

## Contract

The existing signed private generic provider route space gains two **GET-only** endpoints:

- `/v1/mailboxes/<mailbox>/outbox/operations`: `{"operation_receipt":true,"version":1,"items":[{"id":"<job>","state":"queued|sending|accepted|failed|uncertain","accepted_at":null}]}`. Bounded most recent 20 actual submitting actor's jobs, ordered by existing row insertion sequence. Not a delivery guarantee. No recipient, subject, content, payload hash, raw operation key, or other actor's metadata.
- `/v1/mailboxes/<mailbox>/outbox/operations/<operation>`: operation is exactly 64 lower-case hexadecimal characters (native client generates the random key before its single enqueue POST). Response is only `{"id":"<exact job>","state":"...","accepted_at":null|<integer UTC epoch seconds>}`.

Both require the existing signed actor and **both** mailbox can_read and can_send grants, use an exact mailbox+actor+idem lookup, return 403 on denied grants; a missing exact operation after authorization is 404, malformed key is 400. No caller-selected actor, search by subject, provider credential, send invocation, state transition or retry. The authentication nonce continues to be recorded by the existing request verifier. The previous /outbox collection, POST, and /outbox/<job> are unchanged.

Native clients must explicitly negotiate marker `operation_receipt:true,version:1` before allowing generic send. An old provider's 404 for the capability is not proof a mailbox has no prior operation. If a new provider returns 404 for an exact operation after an ambiguous POST, **do not resubmit**. Do not display accepted timestamp unless `accepted_at` is an integer and verified; terminal accepted state alone is not a delivery confirmation.

## Receipt timestamp and migration

`Store.finish()` already records state and exact accepted audit_event in one SQLite transaction after the existing SMTP worker's result. The read-back uses the sole matching accepted audit row (same actor, mailbox, job) with valid integer epoch. Missing, duplicated, or invalid evidence yields null, without backfill or invented date. Other states have null. Additive index only on existing audit_event columns, created by existing schema bootstrap; no table replacement, destructive migration, new store, or state update. Existing old provider processes can ignore the additional index. Backup and review schema change/controlled deployment separately; do not overwrite live-only overlays.

## Isolation and verification

Dedicated synthetic tests exercise lost POST response, exact key beyond last20, idempotency, one fake SMTP DATA, pending/accepted/failed/uncertain, read-only database evidence, cross-actor/mailbox ACL, revoked send/read, exact/legacy API compatibility, missing/ambiguous/invalid historical timestamps, additive index initialization on an existing store, signed actual loopback HTTP, and replay/malformed request protection.
- Five new tests passed.
- Full Python suite excluding the standalone PHP CLI test: 157 run, 5 platform skips, no failures. Separate cross-host actual PHP/Python HMAC comparison passed all three fixed synthetic vectors (legacy POST, capability GET, exact operation GET). No PHP CLI in the isolated Linux test image; existing Mac PHP checked separately.
- Read-only 007 installed-source audit confirmed same atomic terminal state/audit write and generic outbox route family; actual live source includes other overlays, so future application must port only exact hunks onto live source and validate against runtime. No 007 files/database were modified.

Remaining: existing ERP gateway exact signed GET allowlist, default-off native generic sender gate, existing role and mailbox grant verification, generic authorized MIME/attachment/CID path UI and release approval belong to the separate ERP adapter. Greta/Vita independent channel unchanged. No live verification of send or deployment is claimed.
