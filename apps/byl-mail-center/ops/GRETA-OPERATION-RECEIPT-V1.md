# Greta alias operation receipts (provider overlay only)

The existing private alias provider stays authoritative. No new account, actor,
mail queue, SMTP transport, automatic retry, sender override, CC/BCC or attachment support.

## New signed read-only contracts
* GET /v1/alias/greta/operations — exact authorized delegate only, current owner
  send grant and runtime guard required; {operation_receipt:true,version:1,
  items:[{id,state,accepted_at}]} (latest 20 unique existing jobs; no content).
* GET /v1/alias/greta/operations/<64 lower-case hex operation> — exact
  {id,state,accepted_at}; missing is 404 and is not proof of a failed send.
  No resend after ambiguous POST. Native feature must fail closed if capability
  is absent. Existing POST keys (including 32hex) and status/sent API unchanged.
* GET /v1/alias/greta/reply-target/<32 lower-case hex original> —
  {id,recipient,subject} derived by the very same reply resolution as enqueue,
  current alias-visible original only; no general-read/Andy archive expansion.
  Ambiguous/absent/revoked source denied. Worker still rechecks at SMTP DATA.

The original accepted_at is persisted in the same transaction as accepted status;
null or invalid timestamp must not be invented. Accepted is SMTP acceptance,
not delivery confirmation. Collection contains no operation keys, recipients,
subjects, body or credentials.

Existing 900s identical-request suppression previously returned a prior job
without retaining the new idempotency key. New additive
workspace_greta_operation_alias records the mailbox, delegate, key, original
job and request fingerprint in the same transaction. The old canonical job
table remains authoritative. A reused key with different payload is refused.
Historical dedup aliases that were never recorded cannot be reconstructed.
No extra queue rows are created. Old sent/status payloads stay unchanged.

## Deployment boundary
The deployed legacy alias composer and runtime are deliberately not tracked as
full source in this repository. Apply only the exact anchored
ops/stage_greta_operation_receipt.py transform to a new isolated copy of those
two files (source and destination must be separate; destination must contain
"stage" and must not exist). Review diff and original source SHA against current
runtime. Do not use as a wholesale overwrite of overlays. The stage script does
not start a service, read credentials/database/config or deploy anything.
The additive SQL executes only when the designated alias runtime's own install
hook runs under its existing exclusive lock. Back up database/config/source,
verify old signed read/send/sent contract, drain and coordinate the single
service restart outside this package, then enable the native adapter only after
negotiation and acceptance. Rollback: disable native sending first, restore
original source plus canonical queue behavior; keep additive receipt table,
do not delete or reset any job, never retry uncertain operations. No production
connection or real send was performed for this package.

Synthetic-only acceptance: stage existing audited source into a fresh test
folder, work outside the source directory (otherwise Python may import the
unpatched overlay), set PYTHONPATH to staged source first and original audited provider
dependencies second, run ops/tests/test_greta_operation_receipt.py.
Use only synthetic Store, generated signing keys and fake SMTP factory.
