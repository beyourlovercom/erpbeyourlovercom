# Vita normal manual sending and safe reply diagnostics

Scope: authorized signed Vita actor and existing Support mailbox only. Physical SMTP
login remains Support, explicit RFC From/Reply-To remains Vita. Separate private
TLS endpoints, keys, ACL, queue sealing, idempotency, current reader and scheduler
are unchanged. No auto-created or auto-retried messages. Compose still requires
manual confirmation. Only normal permitted recipients are opened; no CC/BCC,
attachments, arbitrary From, or other actors. Reply destination is the exact
canonical single Reply-To, falling back to From only when the header is absent.
Invalid/multiple/absent addresses are shown as errors, not guessed. Vita reply
requires an authorized archived inbox message.

The old C5 pilot restricted both ingress and worker to the owner's test address.
The versioned overlay explicitly enables the normal manual recipient mode in
both, preserving pilot mode as a separate explicit fixture/rollback setting.
The ingress still possesses no credentials/archive access. The worker still
 independently checks actor, mailbox, canonical reply and SMTP identity.
An isolated sender diagnostic cannot prove why a historical failure happened:
the old queue retained no reason. Do not retry or modify historic failures.

Safe new failure codes and optional SMTP 4xx/5xx integer are retained in a
separate additive queue table, never provider text, addresses, credentials or
body. Recovery never retries uncertain sends. Old runtime ignores this table
after rollback; old failed rows are not assigned invented reasons.

Production deployment gate: separately reviewed exact PR; actual active source
hash check; stage isolated copies of the current Support reader and Vita ingress
and worker. Copy mail_reply_target.py into both, vita_send_failure.py into Vita,
and apply ops/apply_vita_manual_send_overlay.py only within isolated stage.
Run ops/tests/test_vita_outbound.py and ops/tests/test_vita_manual_send.py with
actual staged runtime on PYTHONPATH; run actual Support detail fixture. Keep
all prior #1288/#1289/#1290 overlays, reader and scheduler intact. Coordinate
backup and no in-flight work, reader/ingress targeted reload and scheduled worker
quiescence only during atomic replacement, preserve actual queue and archive.
No ACL changes. Before activation validate old failed history, signed actor
readback, real detail projection only where authorized, and normal manual
capability. No real send without specific authorization. Roll back exact source
files and previous ERP release on failure; additive diagnostics table may remain
and is ignored by the former source. Never reset queue state or resend old jobs.
