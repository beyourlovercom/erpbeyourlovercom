# BYL Mail Center V1.1 — M0/M1 isolated foundation
Date: 2026-12-14 (UTC+8)
Work package: BYL-MAIL-CENTER-V11-M0-M1
EXECUTION_PROVIDER: GPT_WEB (bounded synthetic foundation via BYL DC formal OAuth)
Verification: isolated synthetic storage/queue contract; no real mail, no ERP UI, no deployment.
Owner scope: HANDOFF 2026-12-14 sections 0–10; M0–M3 first; Ticket OS excluded.

## M0 evidence
- ERP GitHub main first read d8df5bc5bed67015931fd8c7dd39411367e36647 (#1179); refreshed cc73aa7fcb84401076df0aa54e92a4f14930aee0 (#1183). Actual production current symlink name refers to PR1179 but .release-commit reads 55b44e21fb5e360477f69af1de3d1f03c9dc4d35 (#1180). Do not use symlink label as release truth. /up HTTP 200 on read-only probes.
- Existing archived notification/marketing work: #962, #955, #959; #1156 open, head 0745fdc5581451afbf9bceac130f712a5ef199c6, docs only, marketing integration remains PARKED. No changes to these branches.
- ERP source/runtime: WelcomeMailCenter, KolEmailCenterController, WooEmailManagementController, WelcomeMailTransport, kol_email_settings/tasks, Marketing/EmailCenter, Sync EmailTemplateSnapshotReader. Existing welcome-mail receipt and idempotency semantics retained; not an IMAP mailbox service. Main grep for imap_open, UIDVALIDITY, imap.exmail.qq.com, mailbox_grant, In-Reply-To returned no paths in checked application/config/database/UI/tests. Absence of these matches is not an exhaustive audit.
- BYL-Email-OS main 331cecb346c0c1c39706020cfeba455a651bd274. 007windows source-v305 contains email_sender.py, redis_queue.py, marketing_safety.py, release_manager.py, updater_service.py, logging_setup.py, release gate and recovery tests. Reuse reviewed generic ideas only, never share EDM credentials/data/queues or run its workers for this service. Exact source-v305 Git identity not verified; Git not on Windows shell PATH.
- US Mac mini actual Macmini9,1 arm64, 16 GiB RAM, 8 cores, 504 GiB available, uptime 12 days 14h, 71.83% CPU idle snapshot, 5.69 GiB swap used, 15 GiB used memory including compressor, existing production PHP-FPM/MySQL/Redis, Tailscale/cloudflared. sleep=0, autorestart=1, FileVault OFF; timezone PST, not proof of physical location or cross-border approval. System Python 3.9.6/SQLite 3.51.0/LibreSSL 2.8.3 is a probe only, not a supported production runtime choice. TCP and TLS handshake to imap.exmail.qq.com:993 and smtp.exmail.qq.com:465 succeeded, chain verify 0/TLS1.3, no account authentication.
- 007windows 16.4 GB physical RAM, 12 logical processors; 4.54 million KiB free physical memory, D free 12.5 GB, timezone China Standard Time; existing Email OS dev files and Python 3.12.10. No changes to the existing DC/Chrome/Email OS.
- Parallel work includes #1184 grid preferences, #1183 carrier rules (later merged), #1171 product parameters, #1164/#1165 logistics, #1156 marketing archive. This package owns only new apps/byl-mail-center and this new document.
- M0 is PARTIAL until actual region/company policy, encrypted storage, sustained resource headroom, safe ERP-to-service identity and boot/backup recovery are confirmed. Keep US Mac mini first candidate, not selected for production. No hardware purchases.

## Frozen boundaries
ERP owns canonical employee identity/RBAC/business authorization, UI and business objects; Mail Center owns separate mailbox grants, mail content/attachments/search/outbox/audit storage; Tencent owns actual delivery; Email OS stays per-site EDM. No Ticket OS, no bulk/marketing, no production credentials, no production mail import/send, no merge/deploy in this partial proof.
M1 synthetic-only foundation uses disposable SQLite and files; this is not a production database decision. The independent DB/attachment/outbox behavior can inform eventual implementation. No listener or daemon, no ERP schema/routes/menus changed. Synthetic grants are not ERP identity integration.
M2/M3 real gates: authorized secure ERP settings, encrypted credential vault, permission bridge, provider login, real controlled two-way SMTP/IMAP, folder UIDVALIDITY handling, MIME/thread/Sent reconciliation, disconnect and uncertain delivery, sanitized rendering and ACL. Never auto-resend ambiguous SMTP delivery.
Rollback: isolated draft branch/worktree only; remove isolated proof directory/branch if rejected; no production DB or service changes.
CI/UAT: not passed until exact candidate checks and evidence; real mailbox acceptance is not authorized by synthetic tests.

## Isolated verification
Initial 9 synthetic tests succeeded on us-macmini; follow-up suite adds persisted payload readback and grant recheck. Exact test result and SHA are recorded in the PR evidence. Production /up HTTP 200 before and after the first suite. No daemon installed or started, no production data touched. File/database snapshot was tested only with all writers stopped; crash-consistent encrypted backup and recovery remain unverified. Mailbox grants, outbox payload, attachment bytes are synthetic fixtures only. No credential persistence, actual SMTP/IMAP, or service HTTP authentication implemented.
