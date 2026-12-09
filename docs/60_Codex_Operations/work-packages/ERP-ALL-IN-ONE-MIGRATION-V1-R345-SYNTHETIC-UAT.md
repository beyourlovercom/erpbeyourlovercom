# ERP All-in-One Migration V1.0 — R3–R5 synthetic local restore candidate

Date: 2026-12-08 (UTC+8). PR #1087 remains DRAFT. Owner scope R1–R7 unchanged.

## State
- R3: candidate integrated; synthetic secret proof, existing active administrator and fresh existing password confirmation PASS. Independent security review and trusted real source/target provisioning are NOT completed. No plaintext key transfer, no production credential read, no new key management UI. Existing legacy packages without the optional portable proof are not automatically eligible.
- R4: synthetic-only upload, verified full package, one-click queue and native MySQL/storage restore PASS. Restore routes and worker register only for testing + default-off synthetic flag; hard fence to disposable 127.0.0.1:3319, erp_r345_synthetic, r345_fixture, exact datadir and sibling backup workspace under dev-tools. No real restore route enabled. No public access.
- R5: outside-DB append-only journal, target lock, single-use approval tied to actor/session/hash/target/expiry, worker auto-consumption, authenticated pre-restore snapshot, caught failure rollback PASS. Crash/cut-power reconciliation is fail-closed; automatic crash-time rollback/restart and production host-service provisioning are not validated. Real migration rehearsal must prove external jobs fenced, actual schema/storage consistency, real upload limits and recovery runbook. Do not mark production gate PASS.

## Native UAT evidence
- First full native browser/worker/rollback UAT PASS: D:/ERP/dev-migration-r2-24f4bb27/dev-tools/r345-native-1796709793066.
- Final native UAT PASS after bounded streaming decompression and auto worker pickup: D:/ERP/dev-migration-r2-24f4bb27/dev-tools/r345-native-1796710063260. Harness exit 0.
- MySQL 8.4.11, disposable schema erp_r345_synthetic; browser loopback 18839, headless Edge (no Chrome restart). Source portable encrypted package 61,968 bytes. Generated synthetic credentials only. No real data imported.
- Browser existing administrator confirmation, tampered upload rejection, upload/preview, approval, replay rejection, reload, automatic queue pickup without passing run ID PASS.
- Successful restore: native SQL marker SOURCE plus two actual attachment contents verified. Persisted state completed. Snapshot SHA256 7ac736064f392fcbfd403ad34dac7e0ea6f908773d69a2bb4b2e68a49e9d9765.
- Injected post-restore health failure: actual SQL marker ROLLBACK_BASELINE and two attachments restored from snapshot, persisted state rolled_back. Snapshot SHA256 5b84b77829dbd723c8c1c62706147ec2cc8a58123c19fa3306d6246201f8aae7.
- Screenshot filenames r345-restore-uat.png and r345-rollback-uat.png; local fixture scripts dev-tools/r345-fixture.php and dev-tools/r345-native-uat.mjs. Evidence stored locally, not uploaded with source.
- Final focused PHPUnit 27/27, 141 assertions; Vitest 6/6; Vite + ERP 30-tab build PASS. Native bounded expansion limit and interrupted-journal lock tests PASS. Full repository suite and fresh CI not yet verified.
- Both test runs' lingering MySQL listeners were explicitly stopped only after verifying their unique PID, exact synthetic datadir and port 3319. Final listener check 3308 PID 17944 and 3307 PID 9224 unchanged; 3319/18839 absent. No existing service restarted. Dev attachment roots contain only .gitignore after cleanup.

## Unchanged release restrictions
real_restore_uat: NOT_AUTHORIZED
production_restore: NOT_AUTHORIZED
production_deploy: NOT_AUTHORIZED
No merge, domain switch, source secret extraction, production authorization deployment or actual host migration. Fresh main integration/CI, independent security review, target service isolation and durable interrupted-run recovery review precede any real-data rehearsal. R3–R5 are synthetic candidate closure, not approval of real recovery.
