# BYL Mail Center V1.1 — isolated M1.2–M3 contract

This is **development-only** code. It does not install a daemon, modify ERP routes/schema, expose a public listener, use real mailbox credentials, or send/import production mail. Start with a new disposable private data directory; the previous unencrypted synthetic schema is rejected. No migration of real data is authorized.

## Implemented code contracts

- Independent SQLite store, AES-256-GCM field/attachment encryption, HKDF-separated encryption/index keys, keyed message fingerprints, per-record associated data, wrong-key rejection. Mailbox/actor IDs, timestamps, state and other operational metadata remain visible in SQLite; this is **not** full-volume encryption. Key vault, supported runtime, encrypted offsite backup and key rotation remain deployment gates.
- Loopback-only bounded HTTP server, HMAC-signed ERP actor/method/path/time/nonce/body digest, atomic persisted replay protection, mailbox-level read/send/manage grants, administrator configuration without implicit read authority. Synthetic admin allowlist is not the canonical ERP RBAC bridge. The PHP signing helper proves compatible serialization only.
- SMTP TLS adapter with fixed Tencent endpoint, server identity verification, canonical From, To/CC/BCC envelope, explicit data refusal vs unknown delivery, one claim, no automatic resend. Real networking is disabled by default; no scheduled worker installed.
- IMAP TLS adapter with fixed Tencent endpoint, read-only EXAMINE, explicit initial date floor, bounded pages, UIDVALIDITY replay, per-message transaction, exact-byte cross-folder deduplication, and conservative Message-ID/References threading. No deletions/expunge. A single sync worker per mailbox/folder must be enforced before deployment. Sent reconciliation when provider rewrites content and full threading cases are still outstanding.
- Plain-text message preview, inert HTML withheld, bounded MIME attachment retrieval, reply references resolved under mailbox ACL. Search, chronological paging, business grants, content scanning, persistent worker scheduling, production health/metrics, complete audit/backup/recovery and ERP UI are not yet complete.

## Verification

Run from this directory in a dedicated venv: `python -m pip install --only-binary=:all: -r requirements-dev.txt`, then `python -m unittest discover -s tests -v`. PHP 8.3 CLI is required for the cross-language signing contract. CI uses supported Python 3.12. Local us-macmini tests used system Python 3.9.6 in an isolated venv, which is not an approved production runtime. Tests use synthetic credentials, temporary directories, ephemeral loopback HTTP and injected mock SMTP/IMAP factories only. Never supply real mailbox credentials to the tests.

## ERP contract and gates

ERP pilot settings are implemented at /account/mailboxes: personal `我的邮箱`, administrator `共享邮箱管理`, write-only provider authorization value, explicitly gated connection test, initial scope, default sender. New mailboxes are disabled; no real authentication or live enablement from this page. Require existing ERP account/permission sources, CSRF, authenticated server-side actor, private TLS tunnel, secure key delivery and mailbox/business scope checks. No browser direct calls to the mail service. Existing marketing email routes remain unchanged.

Before enabling real mail: independently verify resource budget, service account/private network, encrypted keys/backups and restore, service startup/restart recovery without affecting ERP, explicit test-account authorization, then one controlled IMAP/SMTP round trip and provider readback. Full M1–M3 acceptance remains incomplete. No Ticket OS/EDM changes.

The ERP gateway is default-off and explicitly limited to local/testing loopback. BYL_MAIL_TEST_PYTHON pointing to an isolated venv enables the actual Laravel-to-Python loopback feature test; run vendor/bin/phpunit tests/Feature/Identity/MailboxSettingsTest.php tests/Feature/Identity/MailboxServiceLoopbackTest.php --no-coverage from the repository root. Actual provider connection and browser UAT are separate gates.


## Isolated operational pilot (M1.4–M3.4)

runtime_pilot.py provides bounded settings-only loopback operation (1–120s), no daemon or mail workers. Use private disposable root and separate random 32-byte store/signing key files. Run test_runtime_pilot.py via unittest discovery; it starts/stops actual local child processes and exercises encrypted offline backup/restore. Restore is deliberately quarantined (no historical grants or queued/sending jobs become active). The bounded 32 MiB backup is a prototype, not a production large-mailbox or offsite backup system. Never restore over a live store.

connection_probe.py is a disabled-by-default exact approved-address authentication contract, and canary_receipt.py is a disabled-by-default read-only exact self-test receipt verifier. Neither is wired to live activation or the current bounded runtime. Tests use mock provider adapters. ERP connection test returns gated 409 until an approved live test workflow exists. Live authentication cannot use the current 5-second synchronous ERP gateway; use an authorized bounded asynchronous service job and status readback. Do not enter real credentials in the pilot or tests. No production service installation or mail send/import was performed.

MacOS L1–L4 operational and browser reproduction: see DEPLOYMENT-MACOS.md. Supported Python 3.12.16 and disposable encrypted APFS/launchd recovery verified; production deployment remains gated.
