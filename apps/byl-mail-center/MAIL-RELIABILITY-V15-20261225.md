# Mail Center recent-window reliability V1.5

Owner scope: automatic provider observation only for recent 48h INBOX and future mail; no historical backfill. Keep read/write credential scope, 007 archive, IMAP/SMTP, shared contact behavior, and existing 48h hot cache. No data migrations.

## Candidate scope
- Existing completed intents, including a historical-origin intent for a still-recent indexed message, are eligible for observation; age >48h is excluded both at selection and observation acceptance. New unobserved messages receive reserved slots; remaining capacity rechecks existing records. Explicit new pending intents take priority. Unknown receipt for one item does not stop independent items. Lost receipt verification and exact UID/fingerprint remain unchanged.
- Signed Vita sender GET adds exact SHA-256 of stored idempotency key and stored reply binding, plus a bounded 48h metadata-only receipt window (200 entries, explicit truncation log). Existing recent-20 message list and sender execution remain unchanged. ERP recovers only an exact current intent within 48h (actor/mailbox/hash and parent binding; forward source stays ERP-local). No automatic resends, no raw keys or metadata returned to the UI. Only confirmed accepted_at produces reply/forward icons, including sent rows.
- Existing Support admin granted read-only access cannot mutate shared read marks; ordinary personal mailbox and Vita retain existing permitted actions.
- 180s quiet poll retained. New synchronization completion, reconnect/tab visibility, or a previous failed list refresh request refreshes first page with a cache bypass; no repetitive full list fetch when state unchanged. Status projection reconciles unread state only for indexed INBOX IDs; no draft/reader interruption.
- Existing hot cache stays intact. Further search parsing, index/schema expansion and permission lease redesign are deferred.

## Evidence and gates
Base main 2fe1d9f9. Candidate tested only in isolated worktree and synthetic database. 007 original ingress source SHA-256 2d152bcf6bd9136a62672c792071889489667ec8106606cae1b4d7d831caa606; exact isolated overlay candidate SHA-256 be886064c452ee63b8f4f127959094b2f790d1b3302ab31912306a7c73f2e3be. Source is not committed; versioned overlay fails on unexpected anchors and preserves original newline convention. Test uses synthetic credentials/SQLite/fake SMTP; accepted job outside recent 20 remains in metadata window.
- PHP focused tests: 32 tests / 747 assertions PASS.
- UI 40 tests PASS; vue-tsc and Vite build/workspace-tabs verified PASS.
- Read-state and worker Python: 16 PASS; exact provider overlay synthetic SMTP/receipt test: 1 PASS.

Separate release authorization required. Check current main and live deployed hashes, compare existing Greta/non-repository overlays, and preserve them in candidate; never replace the whole production release from a clean clone. Verify sender service ACL/pinned transport, worker scheduled task identity, ERP env live read sync=true/history=false, and no historical queue claim. Stage only reviewed files, independently backup originals with SHA and secure access. Roll back by restoring original files/assets and verifying service health; do not revert historical flag, resend messages, delete receipts, reset database or erase evidence. 007 ingress metadata overlay and read-worker file only; preserve credentials, archival data, worker configuration and existing Greta. Controlled service reload only after approval and only if required by changed runtime. ERP source+assets and 007 files must be read back before acceptance.

Post-release verify no history claims; current cohort observed, recent queued intents make progress, 48h hot coverage, genuine receipt recovery (read-only existing accepted facts, no SMTP send), Vita and admin permissions and UI state/reconnect. Actual production execution is UNVERIFIED until authorized release and readback.
