# ERP Independent Restock R6–R7 — 2026-12-08
OWNER_AUTHORIZATION: Explicit "集中执行 R6–R7".
WORK_PACKAGE_ID: ERP-INDEPENDENT-RESTOCK-R6-R7-20261208
BRANCH: feat/erp1-independent-restock-r6-r7-20261208
WORKTREE: /Users/a/AI/worktrees/erp1-independent-restock-r5-20261208
BASELINE: 3275ce4263ae3c13196cce598b98958a9bdebb4f (R5 #1081; #1078 parent).
DEPENDENCIES: #1078 b2855b16 (9 CI checks passed); #1081 3275ce42 (local tests passed; stacked PR has no checks).
DEPENDENCY_TYPE: STACKED_PR
DEPENDENCY_STATUS: local verified; no merge or deployment authorized.
PARALLEL_SAFE: YES; scoped isolated branch; check integration overlap before R8.
FOUNDATION_CHANGE_REQUIRED: NO
MENU_IMPACT: NO.
EXECUTION_PROVIDER: GPT+DC in dedicated worktree.
VERIFICATION_TIER: HIGH_RISK
OWNER_VISUAL_EVIDENCE: agreed independent restock and existing SCM workflow; no new menu, no new workflow. Owner browser UAT remains R8.
SCOPE: link finalized V2 to one or multiple existing SCM tracking batches, with destination identity and exact canonical product-ID quantity bounds; each SCM batch linked to at most one independent order, one link per batch; no copying transport records, no new provider call. Lock and audit binding; no drafts or V1 binding. Use latest frozen V1 for arranged, V2 for final, never mutable draft; confirmed cancellation only before any batch link releases supply, keeps snapshots. Warehouse fixed after V1; final V2 may change quantity but not destination or reference. Forecast subtracts outstanding supply from existing 120-day shipment minus available formula, preserves manual supplement. Linked SCM reduces V2 once: full trusted provider putaway removes batch quantity; known zero putaway counts remaining undamaged; partial unknown putaway deducts only definitely unreceived units, marks received portion uncertain; no provider proof and not delivered counts as expected transit; delivered/conflict/historical heuristic without verified proof marks uncertainty, not assumed zero or still in transit. No stock writes. Unlinked legacy SCM records shown separately as pending reconciliation, not blindly added; no guessing overlap with independent orders or parallel legacy inbound ledger. Existing warehouse inbound stock activation unchanged. No new transport workflow, no factory paper/photo/OCR, no label, no R8 release.
ACCEPTANCE: draft excluded, V1 468 -> V2 444 replaces V1; same batch cannot double count; split batches cannot exceed V2 quantities; wrong warehouse and SKU rejected; full proof removes once, partial/unknown warned; cancellation before shipment removes expected supply; immutable PI/PL, legacy SCM unchanged, no inventory writes; real RBAC and audit, tests, typecheck/build. No production config, API or DB calls.
GIT_DELIVERY: dependent draft PR; do not merge/deploy. Owner UAT/CI final under R8.
ESTIMATED_EFFECTIVE_HOURS: R6 2h, R7 2h planning; actual unknown.
PROGRAM_REMAINING: UNKNOWN WITH EVIDENCE; current track R6–R8 6h planning; R8 excluded.
