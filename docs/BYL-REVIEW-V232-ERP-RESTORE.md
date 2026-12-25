# BYL Review V2.3.2 — recover original review status (ERP P0)

Isolated branch based on main 2fe1d9f9. No production changes or real Woo calls. Existing schema is sufficient and no migrations are added. All three existing production write switches must remain off pending an independent release decision.

## Contract
Both Marketing > Reviews and Product Review Center use the same operation journal and restore action. Restoration uses the existing WOO_REVIEW_DELETE_ENABLED opt-in and sync.operate plus products.operate or marketing.operate. It requires an operator note and explicit confirmation. No permanent deletion or new publication is involved.

Existing DELETE-like trash POST remains recoverable. New requests additionally include the integer rating, original UTC reviewed_at, expected_previous_status (approved or pending), evidence_sha256, and nullable prior_restore_operation_id. Woo must verify the actual current approval status, return status=trash, and echo the proof fields. Existing in-flight legacy receipts remain readable, but unproven historic trash cannot be restored by guessing approval state.

POST /wp-json/wc/v3/byl-review-restore/{id} uses the original remote review ID, product_id, content_sha256, rating, reviewed_at, reason=restore_approved or restore_pending, evidence_sha256, expected_previous_status, and trash_operation_id. The latter identifies the completed current trash receipt. Woo must verify the original approval status saved before trash, all immutable identity fields, and return the same id and exactly the original status. A pending review is never automatically approved.

The existing operation_id, operation_kind, review_version, request_sha256, source_key and canonical_source_key remain mandatory proof. Echo review proof exactly. After any unknown result ERP reads only GET /wp-json/wc/v3/byl-review-operations/{id}; no repeat mutation and no compensating publish. Restoration does not set actual_published_at, edit review content, or reactivate cancelled publication jobs. A later legitimate new trash cycle links to the completed restore ID and is a distinct intent. Unknown and conflicting operations remain blocked until resolved. Audit events preserve the original reason and restore basis.

## Source guard / release
Direct draft service rejects missing, relative and invalid original dates without fallback. Verified-source audit rejects missing evidence notes, changed original/observed hash, future dates or missing original fields. Existing republish consent and order-match rules are unchanged. Direct comparison of current review body, rating and date against durable operation facts blocks a stale receipt after data drift.

Before any real release: isolated Woo cross-contract tests with synthetic reviews, compare production PHP baseline and backup, verify status/ID on both sides, independently approve the write switches. Production rollback is code-only with write switches off; keep operation records and pending receipts. No replacement Feed and no real public review writes during this PR.
