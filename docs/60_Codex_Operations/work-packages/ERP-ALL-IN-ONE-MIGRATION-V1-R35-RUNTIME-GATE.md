# ERP All-in-One Migration V1.0 — R3/R5 formal gate review and R6/R7 hold

2026-12-08 (UTC+8). Owner requests sequential closure R3/R5, R6/R7. No scope expansion. PR #1087 remains DRAFT.

## R3 runtime readiness
- Source /up HTTP 200; current deployed release erp1-restock-pr1089-cf6243bc-20261208. Host-local read-only Laravel config checks returned backup key valid, key ID valid, APP_KEY valid, independent keys, empty previous-key history. Only boolean results emitted; no values read into connector output or transferred.
- Source production runtime does NOT contain RestoreKeyPreflight/portable proof implementation. New proof-bearing package must be created with reviewed compatible source code; legacy package cannot be promoted by bypassing identity checks.
- 007windows older candidate releases 437a31d1, 88b6e508, b0432e01 have APP_KEY present, but none has BACKUP_ENCRYPTION_KEY or BACKUP_ENCRYPTION_KEY_ID. New dev release has no .env. Trusted first-time source/target provisioning and independent security review remain incomplete.
- Personal-computer UX: no repeated backup-key entry; existing local admin confirmation remains. No .env copying, insecure key export, hard-coded credentials or production guard bypass. Real-data R6 cannot proceed on key presence alone.

## R5 interrupted worker closure (synthetic only)
- Added InterruptedRestoreRecovery, journal interruptedId, local reconcile command, automatic worker startup recognition. Only synthetic target fence applies. Verified health_checking boundary after completed database/storage/migration subprocesses can automatically roll back via the existing verified snapshot executor. Pre-mutation interruptions can fail closed; snapshotting/restoring/migrating/reconciling or rollback-failed states remain blocked for host-level reconciliation; do not assume child processes were killed. Power loss during arbitrary destructive stages is not validated.
- Journal rejects ambiguous/replayed target evidence, checks canonical snapshot location, byte size and SHA256, records reconciling and terminal state outside restored DB. Reused existing decrypt/manifest validation and rollback; no duplicate recovery engine.
- Same-file repeated upload UI reset fixed; prior three-run harness timed out before the crash step, after success and ordinary rollback passed. Focused crash re-run passed.
- Native UAT: D:/ERP/dev-migration-r2-24f4bb27/dev-tools/r345-native-1796715165517. Dedicated MySQL 8.4.11, 127.0.0.1:3319, erp_r345_synthetic; browser 18839. Worker intentionally exited 91 at health_checking (after SQL and attachment writes). Journal persisted health_checking, SQL marker SOURCE confirmed. New worker with no run ID automatically reconciled to rolled_back, SQL marker CRASH_BASELINE and two attachments verified. Snapshot SHA256 e046cd3ca6fa4e83f28138f6fe2bba0ee5b1431702796efe3b25993891e35361. Harness exit 0. Screenshot r5-interrupted-recovery-uat.png.
- Focused PHPUnit 28/28, 150 assertions; Vitest 6/6; Vite and 30-tab build PASS on candidate before main integration. Previous ddf23eaf CI 4/4 PASS. Fresh merged candidate requires new CI.
- Explicitly stopped only verified synthetic 3319 listener after each harness. Final 3307 PID 9224 and 3308 PID 17944 unchanged, 3319/18839 absent; dev private/public contain only .gitignore.

## Real runtime isolation gate
- 007windows admin token present, active network category Private, Private and Public firewall profiles disabled; Domain enabled. Hyper-V/containers service vmcompute/hns/vmms not found, Docker/Get-VM not found, wsl list exits 1. No effective separate offline runtime verified. Do not change global firewall, network adapters or restart existing services.
- Existing native test fence only admits synthetic DB 3319, specific username/datadir and testing mode. Do not relax it to accept real production data without reviewed dedicated target provisioning, outside-DB durable worker and egress/side-effect isolation (including restored jobs, API credentials, Woo/warehouse/shipping/email). Actual source attachment size ~51.2 MiB; final D free 22570995712 bytes. Real database and decompression/snapshot space still require measured preflight.
- R6: prepare reviewed same-version portable source backup, configure matching keys through trusted host-local method, prove target read/write isolation + external egress restrictions, then real-data rehearsal under separately recorded Owner approval. No real data imported or exported in this round.
- R7 preparation: latest main aa933472e4805ff62c3814389c065bcdb08abfd1 integrated into feature branch; compare of previous main and ddf23eaf found 21 main-side changes and no path overlap. No main merge or production deployment; fresh candidate CI and final real gate pending.

real_restore_uat: NOT_AUTHORIZED (separate real-data gate not opened)
production_restore: NOT_AUTHORIZED
production_deploy: NOT_AUTHORIZED
No domain switch, dual-active ERP, global security changes or source secret transfer. R3/R5 formal gate not fully closed; R6/R7 release execution held.
