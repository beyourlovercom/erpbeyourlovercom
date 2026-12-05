# ERP1 Data Lifecycle Management V1 — operating contract

Owner approved the source-first R2–R7 plan and minimalist administrator health surface on 2026-12-04. This implementation changes ERP1 only. All source checks are semantic, not reduced polling cadence.

| Class | Online policy | Recovery/protection |
|---|---|---|
| L1 orders, products, shipment, costs, stock movements, finance | indefinite under existing business rules | existing backups; never lifecycle purge |
| L2 staff, security, approval, true transitions, unresolved exceptions | retain; no age purge | immutable evidence; OMS repeat count only for exact same stable bound attempt/status/reason |
| L3 automatic Woo audit snapshots | 30 days; latest remains online | archive original bytes for eligible actorless inbound snapshots with no request or historical Laravel synthetic Symfony request on loopback; browser, non-loopback, employee and unrelated actions excluded; accessible in order timeline |
| L3 successful automatic Woo/accounting sync items | 30 days | run headers, errors and manual items retained; original run detail and order timeline rehydrated |
| L3 healthy repeated stock reads | 7 days, first/last daily checkpoints; failure days protected | archive exact redundant observations; current reference unchanged |
| L3 repeated OMS observations | 30 days; preserve first two, last, every change, legacy/unbound and aggregate proof | verified encrypted archive; existing duplicate-prevention checks remain online |
| L4 temporary/preview artifacts | existing feature-specific expiry only | future cleanup must declare dependencies and test non-use; no generic purge in V1 |
| L5 encrypted archives/catalog | retain; no auto-expiry | two copies, AES-GCM existing backup key, SHA-256 manifest, atomic DB catalog, mirror read fallback |

## Deployment and recovery
- Run composer/npm builds, regression tests and Local UAT. Require production authorization before migrations/deploy. Ship preview mode first.
- Set ERP_DATA_LIFECYCLE_DIRECTORY to private durable storage outside release/public path; ERP_DATA_LIFECYCLE_MIRROR_DIRECTORY to independent mounted filesystem (not merely another folder on the same disk). Backup encryption key must be recoverable securely. Include catalog in standard DB backups and archives in independent protected backup policy.
- Daily 03:30 Asia/Shanghai scheduler checks bounded batches. Default ERP_DATA_LIFECYCLE_APPLY_ENABLED=false. No unapproved production deletions.
- Preview: php artisan erp:data-lifecycle --table=audit_records --limit=500. No row contents are printed. Review candidate policy and SHA-256 token. Then after authorized backup/mirror/restore rehearsal, explicitly enable apply and run php artisan erp:data-lifecycle --table=audit_records --limit=500 --apply --expect=<token>. Re-preview each batch; stale tokens fail closed. Same for other allowlisted tables. Never run one unbounded transaction. Scheduled apply only after explicit production enablement.
- Catalog entry and online deletion commit atomically after both archives read back. If transaction fails, unreferenced encrypted files can remain (safe, not online history). Recover an isolated SQLite clone with catalog and required parent records: php artisan erp:data-lifecycle --table=audit_records --scope=<order-id> --restore. This is intentionally prohibited on production/MySQL. Scope inspection without --restore is read-only. Restore original IDs, reject conflicting rows. A real production restoration is a separate authorized operation.
- Health /settings/database/ (link from /settings, no new sidebar menu) is administrator only; MySQL data+index values are metadata estimates, not physical filesystem accounting. Growth uses real daily samples; no historical fabricated values. Deletion frees logical space for reuse; OPTIMIZE/table rebuild is not automatic, may lock tables and requires a separate maintenance window.
- Legacy tracking hold remains a recoverable outbox exception; existing outboxes are marked on next proven repeat. Historical skipped hold run items and unresolved errors remain available until separately reviewed, not blindly deleted.
- V1 does not introduce global temporary-table purge or historical inventory/finance deletion. A new migration declaration and regression suite are required by CI. Review remains necessary for new writer semantics; CI does not prove arbitrary future PHP is safe.

## R5 follow-up — legacy console provenance (2026-12-05)
Production read-only audit found 44,191 actorless Woo update snapshots with Laravel console-created Symfony user-agent and loopback IP; the previous null-agent filter excluded all of them. Preliminary age/latest-qualified count: 36,270 (~148.08 MB JSON payload, not guaranteed physical savings). 27 actor-attributed inbound update records remain protected. The R5 selector recognizes only the exact existing action/source/reason/entity/age identity plus actorless null-request or synthetic loopback metadata; unknown/browser/non-loopback records remain online. All originals must still be verified and recoverable from two independent encrypted archive locations before any online removal. No production apply or table rebuild is authorized by this change.
