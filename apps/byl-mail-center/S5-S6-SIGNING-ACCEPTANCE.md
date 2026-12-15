# S5–S6 — ERP signing-key and joint acceptance
2026-12-15 Asia/Singapore. V1.2 ordinary directory deployment, base 8510123db1e82c4d6132879039e0ea91e445364c.

## Verified
- BYLMailCenter native SCM remained Running/Auto (PID 81252), exact private listener 100.99.21.57:18746, daily backup last result 0, M: absent, ERP /up HTTP200. No change to Windows storage/service architecture.
- ERP gateway now supports BYL_MAIL_CENTER_SIGNING_KEY_FILE: raw exactly 32 bytes, absolute canonical regular file, same ERP Unix effective user, private parent directory and file mode, no symlinks, no simultaneous legacy secret or fallback. Legacy base64 remains only for existing isolated pilot compatibility. Production gate remains unchanged (pilot + local/testing).
- Unit/feature tests 12/12, 126 assertions; actual isolated Laravel service loopback uses local raw key file. File-key E2E runner uses fresh synthetic key and disposable private root; browser offline/pilot tests 3/3 and cleanup PASS.
- erp_preflight.php CLI accepts endpoint, peer, public CA path, locally provisioned key file path (not secret arguments). Read-only signed health 200, replay rejection 401, invalid signature rejection 401; no body/key/header logging. Tested against actual same-host synthetic TLS fixture with fresh disposable cert and key, positive and wrong-key negative PASS, cleanup PASS. This is not a permanent Windows/ERP authenticated connection.
- Actual ERP UAT host preflight confirmed missing key file, exit 2, no network request. Public CA previously verified, file exists. Prior blocked remote signing-key transfer has not been retried, routed elsewhere, or overridden. No production config edits, permanent firewall rule, credentials disclosure, provider traffic, mailboxes or production release.

## Required local operator provisioning and acceptance
Use an authorized administrator's approved secret-management process to provision the corresponding raw service signing key to a private, canonical file on the ERP host. Do not send key values through chat, console output, logs, command arguments, or GitHub. Do not attempt to bypass any blocked remote transfer. ERP process account must own the file and containing directory; directory mode 0700, file 0600 or 0400. Use the existing independent API key, not database, backup or TLS private keys. Until authorized provisioning is actually complete, S5 remains BLOCKED.

On the authorized ERP host, using its service account, run the preflight with file paths only:
    php apps/byl-mail-center/erp_preflight.php https://100.99.21.57:18746 100.99.21.57 /absolute/private-ca.pem /absolute/api-signing.key
A scoped peer firewall connection must be authorized and established for that actual test; earlier temporary test rule is removed. Require S5_READ_ONLY_SIGNED_PREFLIGHT_PASS on the permanent service. Do not open the public Internet or use plaintext.

After actual signed health passes, approve controlled settings-only service and isolated ERP joint browser acceptance, exercising authenticated employees and shared mailbox ACLs without provider send/receive. Production settings gate/release and real provider activation require the existing M9 acceptance and authorization, not merely a successful local test. S6 is not complete until actual joint acceptance; PR remains draft.
