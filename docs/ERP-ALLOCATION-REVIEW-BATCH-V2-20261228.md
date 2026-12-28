# ERP Allocation Review Batch V2.0 — implementation and deployment acceptance

## Incident and architecture

The browser previously looped over every selected order and awaited individual POSTs. On a real 46-row operation, origin received 36 requests: 28 HTTP 200, 5 client-cancelled HTTP 499, 3 business 409. All five 499 decisions committed, one HTTP 200 also surfaced a browser failure, and ten never reached origin. Do not infer failure from a disconnected response or resubmit the whole selection.

V2 admits one scoped UUID + exact payload to durable database tables. The operation is processed independently of the browser, one order transaction at a time. Approval and receipt commit together. Replaying the same UUID/payload returns original receipts; different payloads conflict. The worker reenforces current administrator permission, exact allocation and review identity, then invokes existing decisions. Existing/changed decisions are not replayed. Unexpected infrastructure failure leaves an atomic rollback, increments a bounded attempt counter, and after three unsuccessful attempts remains visibly uncertain. Queue accelerates processing; the background recovery command independently continues admitted DB rows in bounded chunks. No external warehouse CREATE is added.

UI reads operation status, polls per batch, differentiates succeeded / already processed / pending / conflict / blocked / uncertain and resumes on page re-entry. Explicit recovery uses same admitted UUID. A lost response never authorizes blind retransmission. Acknowledge pending operation before leaving; do not use a fresh operation key to retry an ambiguous receipt.

## Manual review drift

New snapshots bind semantic recipient/address and SKU/quantity identity, not touched timestamps or unrelated revisions. Address field hashes stay server-side. A legacy fingerprint mismatch is explicitly presented as legacy changed fields, never reconstructed from missing evidence. For unchanged selected manual physical warehouse/item/quantity/service, current address details, current quote, stock/unknown evidence can be revalidated and explicitly approved in the same original assignment. Confirmation HMAC binds actor, exact review, current facts, stock and price evidence; stale or altered inputs invalidate it. Actual product quantity/identity changes, unsupported destination route, cancelled/refunded orders, incompatible warehouse SKU changes, lifecycle and provider dispatch protections are unchanged. No shipment is sent by review, and no positive stock or reservation is invented.

## Deployment gate (not executed in development)

1. Review exact Git head + all CI checks, verify isolated browser acceptance and synthetic mixed 46-row/rollback/replay/ACL tests.
2. Back up DB and current runtime; apply additive two-table migration before code swap. Verify queue and scheduler healthy. No actual business approval for UAT. Verify health, existing logistics page, and signed-in read-only receipts.
3. Ask operator to execute next real batch and compare exact ledger receipt counts with authenticated order states. Existing cancelled/refunded or stock exception orders require human decision, not automatic replay.
4. Rollback by stopping new batch admission and draining/reconciling existing authorized operation receipts. Restore previous app revision only after preserving ledger; do not drop operational evidence or replay approvals. The migration down is for disposable/unused tables only.

No production deploy, database migration, real-order approval or warehouse API request performed in this implementation.
