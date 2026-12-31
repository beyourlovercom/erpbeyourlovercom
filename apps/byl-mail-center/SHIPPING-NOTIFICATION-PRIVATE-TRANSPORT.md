# Independent shipping notification transport candidate

This is a separate shipping lane, **not a mailbox, manual compose path, or replacement for Vita/Support**. All runtime flags are OFF by default. No deployment, DNS change, service install, mailbox credential change or SMTP send is part of this candidate.

## ERP contract

The server-built payload is exactly `{to, subject, text, html}`; submit adds a fixed 64-lowercase-hex `idempotency_key`. Sender is always `shipping@beyourlover.com`, Reply-To always `support@beyourlover.com`, one recipient only. No caller-controlled envelope, login, BCC, attachments, template HTML images or alternative destination.

POST `/v1/shipping/outbox` once, GET `/v1/shipping/outbox/{key}` for exact status. Requests use existing BYL-MC-V1 HMAC framing with independent key and fixed actor `erp-shipping-service`, a 60-second nonce window and replay prevention. Responses include `X-BYL-Shipping-Receipt`: HMAC-SHA256 over the JSON array `["BYL-SHIPPING-RECEIPT-V1", method, path, request_nonce, HTTP_status_as_string, SHA256(raw_response)]`. The ERP checks pinned private HTTPS, this receipt signature, exact operation identity, fixed sender/reply-to, and original request hash.

Receipt fields: `idempotency_key, state, request_hash, sender, reply_to, accepted_at, failure_code`. States: queued/sending/accepted/failed/uncertain, plus not_found/unavailable for reads or disabled provider. Only explicit SMTP server DATA 250 is accepted, not delivery/receipt in customer's inbox. An ambiguous POST is uncertain; use GET only. The same operation key and identical bytes return the existing receipt; changed bytes conflict. A missing operation after ambiguity is NOT an authorization to blindly resubmit.

## 007 candidate

Files: `shipping_notification_provider.py`, `shipping_notification_runtime.py`. Use a separately provisioned **shipping-notifications** ordinary private NTFS directory (fixed basename), dedicated encrypted SQLite `shipping-outbox.sqlite3`, separate HMAC key plus AES-256-GCM payload key, independent service identity/listener, private tailnet-only peer/IP and TLS certificate. Existing VITA, Support reader, mail worker and queues are never imported or accessed. Dependencies are existing pinned `requirements-windows.txt`.

The exact private config keys are `enabled, smtp_enabled, shipping_alias_verified, root, bind, peer, port, api_key_file, payload_key_file, tls_cert_file, tls_key_file, smtp_password_file`. All three booleans must be independently verified and explicitly true before starting. Private files are separately provisioned; key files raw 32 bytes and distinct. The runtime expects **Support SMTP authentication with approved shipping alias**; SMTP AUTH is fixed support@, MAIL FROM and From fixed shipping@. Confirm Tencent alias send permission with an approved test before enablement. Do not use or copy the live manual mailbox credential without the owner's separate provisioning approval.

For future authorized installation: create dedicated private service/ACL, verify exact identity and sealed credential/read-only configuration, provision new signing key independently, restrict listener to nominated ERP peer over private TLS, validate disabled state, verify provider status and signed receipt in isolated fixture, then separately authorized one real test. Never enable live mail based only on synthetic success. Do not open public port or use shared manual sender.

Each queued operation has a 60s provider claim/send deadline. The ERP should submit bounded batches with throughput matched to the independent worker; expiration is a visible terminal failure, not a silent retry. A worker atomically claims queued→sending only once; after explicit DATA acceptance records accepted_at; timeout after DATA is uncertain. Crash while sending remains sending and is never reclaimed automatically. Only an exclusive stopped-worker maintenance operation may record abandoned claims as uncertain, never resend. Terminal rows retain exact hash/receipt but purge encrypted message payload. Stop/config/credential changes fail closed. No history replay.

## Local no-network verification

`PYTHONPATH=apps/byl-mail-center python -m unittest discover -s apps/byl-mail-center/tests -p test_shipping_notification_provider.py -v`; fake SMTP solely. Laravel `php artisan test tests/Feature/Logistics/ShippingMailPrivateTransportTest.php`. Neither uses live credentials or contacts a real recipient.
