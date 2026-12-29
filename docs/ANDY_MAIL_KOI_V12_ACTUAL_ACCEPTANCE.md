# Andy Mail Koi V1.2 actual acceptance and provider continuity

## Scope and result

The native interface remains subject to the frozen 50-feature acceptance matrix. Synthetic tests do not establish full real-account acceptance. The initial authenticated read-only canary on 2026-12-29 returned the correct Owner account and capabilities but failed list acceptance; it was explicitly rolled back, with the former application and fallback retained.

Two separate causes were reproduced against the actual authorized read provider using independent old and candidate ERP source with MySQL read-only:

1. The temporary canary's private Laravel FileStore directory was inadvertently created with 0600, which lacked the directory execute bit. This was a preview-only issue, fixed in the isolated harness by restrictive umask 0077 and default FileStore permissions (directories 0700, files 0600). No production cache policy was altered.
2. The installed generic mail service was missing the repository's existing `include_ids` search contract. Capture returned a complete 122-row authoritative unread set but the fixed search rejected that parameter (400, surfaced as ERP503). The Support reader already supported the contract. Existing main source `apps/byl-mail-center/service_api.py` and `mailbox_workspace.py` provide the narrow signed API field, validation, conflict guard and bound JSON SQL predicate applied before pagination.

## Exact generic provider deployment

Only the installed generic provider's two source files were incrementally aligned to the existing include_ids contract. The separate Support reader, Vita sender, canonical mailbox DB, identity/key/config files, and all other runtime differences were retained. No deployment secrets, signing material, mailbox IDs, message IDs or content are included in this receipt.

| File | Before SHA-256 | After SHA-256 |
|---|---|---|
| service_api.py | 66a8f641c1d2d6037b95d96bb2244e355559c9b4e79b9d1d52026069292c983f | a8c5efeb36a81287bf01c2194b70bd0239064dd5fbc3eabfbfe0b5cb9eddc627 |
| mailbox_workspace.py | 71a2db69448b0811b3a53e9e60815217de706519290190b45c614d02d7b54a30 | 019583f58356c4c2b921263a771db2689a96d893b585c5801d684fa618149629 |

The staged manifest covered 26 source files; precisely two differed. The exact diff hashes were respectively 8beb2280340a2615e79987d60685780a75d6f4b4afb61409f3bb1aff06ffbdf2 and 93155ec86273b1c8ce4e9a65df3cfe8c9f730c471b70b1524a33d5f0ebc7d56b. Exact original files and ACLs are backed up locally. No database migration was requested.

- Synthetic signed service/SQLite: frozen 122 IDs, new arrival excluded, 50/50/22 matching unique results, malformed and cross-actor request denied, existing receipt v1 marker unchanged.
- Independent actual authorized read-only loopback: real inbox capture 129, selected exact 122 real IDs (not the ERP unread count), pages 50/50/22 all exact, unknown actor403 and malformed400. The existing key was used only inside the process; no key copies or primary DB writes. Eight query-only transactions verified, no sync or sender worker. Temporary listener closed.
- The single generic provider maintenance was gated on no active HTTP connection, no queued/sending operations and idle sync; no active ERP draft/send request observed in preceding minute. The first atomically replacing attempt failed before file changes because of an empty backup-path Windows API argument; original files and service were restored and verified. A same-volume nonempty backup atomic test passed before the one authorized retry. The retry deployed exact file hashes and ACLs; separate Support and Vita processes remained unchanged.
- Signed postdeployment real Owner profile: existing permission and 3 canonical receipt rows verified, status200. The exact fresh real frozen list across the two authorized mailbox scopes returned 200 with 50 visible rows and authoritative per-mailbox counts 122 and 14 at the time; all 10 upstream authorization/capture/search reads 200. ERP test connection remained read-only, no shared Redis writes or real send/sync action was performed. The existing source's unavailable case did not become silently successful or skip authorization.

## Remaining acceptance boundaries

The 50-feature real-account gate remains incomplete. Actual controlled writes (draft/save, read state, sync, send, order/ticket fixture) require the already-defined narrow explicit fixtures. No actual customer mail was sent, no actual order/ticket was associated or created by this check. Existing ordinary ERP Mail fallback remains. The generic draft reliability changes are separately regression-tested before the next full CI and candidate browser validation. The remote-image isolated helper scope remains conditional on explicit approval and real browser verification; no broad CSP relaxation.

### 007 isolated actual-account canary 2026-12-29
Read-only candidate at exact 4cf082e used independent new browser profile only; existing ERP SSO authorized Owner and two original mailbox scopes, actual unread count 141–142 and frozen list pagination controls. Actual Support history/Sent search 43794 had zero originals, global all-mail search showed the matching aggregate. Switching view exposed an indefinite exact-body verification placeholder; stopped the canary and restored the precise previous origin config/worker master, removed deadline, independent watcher ended, normal ERP/mail/legacy/anonymous boundaries restored. No actual mail send, draft, read-mark, synchronization, order/ticket mutation. MySQL session READ ONLY and authority GET-only confirmed; no shared authority mutation.
- Same-source generation defect reproduced using compiled isolated browser: global list keeps exact original, route updates selected account while original ID unchanged, cache/verified source invalidated but selected-id watcher does not restart GET (verified=0, waiting=1, error=0). Minimal one-time fresh exact authorized GET after unchanged-source mailbox switch; denial clears and does not loop.
- Actual canonical personal Sent list 50 valid read projections but two exact GET details incorrectly projected unread because provider original-body response lacks unread/direction and ERP read-map default was applied. Both old/candidate actual GET200, correct original and body present. Added native-only exact signed Sent membership through existing include_ids search (no provider update, no new grants) before normalizing sent read state; delegated folder-specific route still authoritative. Actual two existing read Sent originals then returned exact read=true and body present in 2.02/1.47s; one extra canonical membership check ~0.89/0.82s. Forged Inbox as Sent denied before body access; malformed direction fails closed. Keep latency measurement honest; actual final browser acceptance not yet complete.
