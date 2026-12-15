# BYL Mail Center — macOS controlled deployment gate

Status: L1 installed; L2/L3 disposable operating-system UAT passed; L4 synthetic browser UAT passed. This is not permission to enable a real mailbox.

## Approved isolation target

Use the existing US Mac mini only, and the standalone 3.12 runtime under the dedicated service account. Do not alter global Python, ERP, Chrome or other services. Production must not run under the current interactive administrator. A dedicated non-login, non-admin system identity and a boot-level launchd service are required. The actual service account and its data paths must be provisioned during an explicitly authorized local administrator operation. The currently available remote session cannot complete noninteractive administrator authorization.

An AES-256 encrypted APFS volume is to contain the service store, attachment data and operational logs. Independent store/signing/backup keys are required, not the ERP app key. Long-term volume unlock and key custody must be designed using an approved restricted OS-backed credential store and separate recovery custody; never put the unlock value or real mailbox authorization code in command arguments, chat, source, logs, plist or shell history. Keep backup key separate from the backup artifact and production store. A disposable mounted image with ephemeral test keys does not meet this production requirement.

## Mandatory pre-activation verification

- Owner/local administrator confirms service identity, mount ownership, restricted key custody, startup/unlock policy and company data location.
- Install versioned service files from the exact approved Git commit under the service identity. Use a private loopback endpoint with signed ERP actor and explicit settings-only allowlist; no external listener. No real provider worker or mailbox activation while testing.
- Verify start, stop, process death, restart and power recovery by an approved non-disruptive service-level test; host reboot is a separate scheduled approval, not performed during this work package. Ensure there is no duplicate service or worker.
- Conduct 24-hour observation of ERP health and independent service health, process RSS/CPU, host memory pressure/swap, disk growth and errors against pre-deployment baseline. Current swap is high; low-volume settings tests do not establish production capacity. Stop the pilot if ERP health degrades or sustained pressure increases. Do not infer pass before actual observation.
- Validate encrypted backup off the data volume, independent recovery-key availability and restore to a fresh quarantined destination. Restore must not reactivate old credentials, grants or queued/sending work. Bounded backup prototype is not large-volume production backup.
- Release only after exact-head CI, browser UAT/Owner acceptance and explicit release approval. Actual provider authentication needs a bounded asynchronous job and exact approved test account. L5/L6 only after this gate; no historical import or automatic resend.

## Disposable reproduction

Run the Mac OS UAT from the repo with the supported isolated Python and private runtime directory: tests/macos_runtime_uat.py (under apps/byl-mail-center). It creates only a random disposable image and temporary GUI launchd label, uses synthetic data, and removes both. The encrypted-volume and automatic-restart proof does not establish durable unattended key custody.

Use the existing ERP browser runner with BYL_E2E_BROWSER=chrome, BYL_E2E_SUITE=mailbox-offline or mailbox-pilot and BYL_MAIL_TEST_PYTHON pointing to the isolated Python. Both use a disposable SQLite fixture; mailbox-pilot runs a settings-only synthetic service. Never enter real account credentials into these fixtures.
