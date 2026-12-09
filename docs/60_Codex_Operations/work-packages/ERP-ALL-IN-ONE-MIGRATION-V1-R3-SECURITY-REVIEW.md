# ERP All-in-One Migration V1.0 — R2 closure / R3 security review candidate

Date: 2026-12-08 (UTC+8)
Scope: R1–R7 frozen by Owner. PR #1087 remains DRAFT. No release authorization.
R2 native UAT: PASS on 007windows, baseline adac27e6e28d78ce7392050b9cc9fcb03bbe87fe.
R3: candidate implementation, independent security review pending.
real_restore_uat: NOT_AUTHORIZED
production_restore: NOT_AUTHORIZED
production_deploy: NOT_AUTHORIZED

## R2.4 evidence

- Fresh disposable MySQL 8.4.11, 127.0.0.1:3318, erp_r24_synthetic; runtime identity confirmed using port, schema and actual datadir. Existing ERP1/ERP2 ports 3308/3307 not modified.
- Synthetic data only, full migrated schema (234 migration records), one synthetic marker and two synthetic files. All credentials generated locally for this temporary instance; no production credential read or transfer.
- Existing runtime binaries; no Chrome installation or restart. Separate headless Edge browser; local origin only.
- Browser create and reload queued task PASS; independent backup_manual worker exit 0; queue pending 0; native mysqldump / actual tar/zstd/AES-GCM / browser download PASS.
- Artifact: byl-erp-full-20261208-040505.tar.zst.enc; 62312 bytes; SHA256 a9bf77682656b574c2c1c77852a2f3075b07643531ec43437bef44cc88db2995.
- Authenticated decrypt, native SQL marker, two attachment bytes, three component SHA256 and downloaded artifact SHA256 all verified. No database restoration performed.
- Evidence directory: D:/ERP/dev-migration-r2-24f4bb27/dev-tools/r24-native-1796702647158; screenshot r24-backup-uat.png. Test processes terminated; existing 3307 and 3308 listeners confirmed.
- Earlier attempts failed closed on Windows path identity, isolated PHP router cwd and unavailable Chrome distribution. Fixed test harness only; no bypass of old fixture database ACL. Final test process exit 0.
- R2 prior 15 PHPUnit/73 assertions, 6 Vitest, Vite build + 30-tab verification. CI checks passed on adac27e6; fresh CI required for subsequent commits.

## R3 proposed security design (review required)

1. Reuse BACKUP_ENCRYPTION_KEY, BACKUP_ENCRYPTION_KEY_ID and APP_KEY via existing trusted host-local deployment secret configuration. No plaintext key, .env, credential copying, backup key wrapping or web key entry. Do not fetch secret values through GPT or DC. Authorized first-time provisioning is distinct from daily restore. Source and target key IDs are nonsecret identifiers, not authentication.
2. Keep native BYLENC01/backup-format-v1/.tar.zst.enc. Authenticated decryption must succeed before trusting header or manifest; reject missing/mismatched configured, header and manifest key IDs. Legacy artifacts lacking R3 proof are not automatically eligible for portable restore.
3. APP_KEY proof candidate: reuse Laravel Encrypter with exact current key, fresh random challenge, authenticated ciphertext; proof is nonsecret metadata inside a future authenticated manifest, never the key. It is not yet emitted by ManifestBuilder. Only after independent review may this additive field be integrated. APP_PREVIOUS_KEYS nonempty requires separate rotation/history review; no silent key fallback. Do not include production API credentials or automatically enable external jobs.
4. Existing backup.restore is independent of ordinary backup.create/download and business module grants. Reuse active user and backup.view/manage/restore; require existing Fortify password confirmation within 300 seconds. Default authorization_enabled=false (no environment activation added in this candidate).
5. Existing erp:user:create provides interactive hidden-password initial administrator provisioning; no anonymous restore, hard-coded password, web bootstrap or local bypass. On clean targets, establish trusted local admin through reviewed host-local procedure after verifying the target instance. Do not change global role grants.
6. R4/R5 must bind explicit one-time approval to exact authenticated actor, session, preview hash, target identity, expiry and isolated durable run record; reject replay, changed target, changed package and revoked permission. The candidate guard alone is insufficient to execute restore. Preserve independent audit outside restored DB.
7. No restore HTTP route, CLI restore command, real credentials, real decryption, production mutation, restore permission deployment or domain switch added by R3 candidate. Real restore requires independent security approval plus R4/R5 isolation/rollback gates and separate Owner authorization.

## R3 implementation and verification

- RestoreKeyPreflight: fail closed on missing/invalid 256-bit backup key, key ID, APP_KEY, reused keys, previous-key history; exact application-key proof and authenticated package identity checks.
- RestoreOperatorGuard: disabled by default, active actor, independent permissions, fresh password confirmation; no route binding or destructive functionality.
- RestoreSecurityPreflightTest: 3 synthetic tests; combined R2/R3 local PHPUnit 18/18, 111 assertions; PHP lint PASS.
- Still pending: independent review of proof design, exact source/target trusted configuration and key rotation handling, one-time grant binding and persistence, R4 route integration, R5 replay/concurrency, real restore authorization. Do not mark R3 final PASS or activate restore until approved.

