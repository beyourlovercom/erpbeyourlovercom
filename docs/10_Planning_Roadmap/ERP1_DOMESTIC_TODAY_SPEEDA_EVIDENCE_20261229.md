# ERP1 Domestic business-day and Speeda delivery evidence reliability

- WORK_PACKAGE: ERP1-DOMESTIC-TODAY-SPEEDA-EVIDENCE-20261229
- OWNER AUTHORIZATION: 2026-12-29, two scoped fixes, formal release and acceptance after verification.
- BASELINE_MAIN_SHA: 7cc8f6bd67148046817c92bbfffcc37d5eeab748
- EXECUTION_PROVIDER: GPT_WEB
- HOST: US Mac; isolated worktree, SQLite and MySQL; China Mac read-only production UI acceptance after release.
- Scope: OrderProgressQuery domestic today/provider and filename; existing Speeda delivery-evidence gateway, ingest, command and tests. No schema/global timezone, shipping, order status, inventory, financial or Woo write changes.

## Evidence

At 11:32 CST on 2026-12-29, #1361 shipping tracking readback and all seven Woo handoffs passed. The independent delivery-evidence task had 786 exit-1 runs among 798 scheduled invocations since December 12; this predates #1361. Three targeted read-only existing-provider queries returned HTTP 200 and valid `trackDate` strings but unsupported `trackContent`. The exact seven-character statuses were not matched by a bounded known-phrase list. No provider payload, tracking number or customer details retained in this document; no confirmed status mapping is inferred. The repository's documented endpoint does not enumerate the specific observed status; retain it as unclassified until a confirmed source mapping exists.

## Behavior and acceptance

- Asia/Shanghai business day: half-open instant bounds, independent of application UTC and MySQL Pacific session timezone; indexed column comparison, no historic data rewrite. Test winter/summer DST and exact midnight boundaries, today provider export and pending views.
- Keep existing verified nonterminal evidence and terminal delivery evidence paths; explicit carrier handoff/future status, unknown and invalid date do not create factual evidence. Require a terminal statement for delivered, not a substring. Preserve manual evidence, current delivered status, checkpoint order, provider identity and strict timestamp validation.
- Each scoped shipment is processed independently; expected unresolved evidence remains isolated and explicitly counted. Actual transport/processing exceptions remain exit 1 after processing the remaining rows; log bounded reason counts and `partial_failure`/`failed`. Unknown/invalid status remains `unresolved_evidence` warning with no false delivery or erased prior evidence. Preserve only the existing evidence scheduler and cache cadence, without manual re-polling or history backfill.
- Production: exact-head CI, incremental runtime files only; preserve #1359/#1360/#1361 and shared configuration/assets; scheduler refresh only when idle if needed; actual domestic tabs read-only and natural delivery evidence log proof. No manual carrier submission, website writes, or forced full-history sweep.
