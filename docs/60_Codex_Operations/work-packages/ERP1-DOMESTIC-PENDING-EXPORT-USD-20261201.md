# ERP1 Domestic Pending Export USD — 2026-12-01

- Owner approval: 2026-12-01, "pass，按照建议执行下一步".
- EXECUTION_PROVIDER: GPT_WEB; VERIFICATION_TIER: DAILY.
- Baseline: origin/main 8945b8ba; dedicated worktree /Users/a/AI/worktrees/erp1-domestic-export-usd-20261201; branch fix/erp1-domestic-export-usd-20261201.
- Scope: ERP1 pending batch XLSX and SKU-merged XLSX, existing amount column only. Preserve 4PX/Weship frozen declaration fields, Today Orders report, original order/finance data, headers, tracking return and eligibility.
- Existing financial transaction-to-USD snapshot first, otherwise Settings FX manual mode or existing ECB cache only. Zero and USD unchanged; unavailable rate fails with order reference and currency; no live external FX call or finance writes. Existing blank amount semantics unchanged.
- Parallel: checked open implementation PRs #1005/#1006; no overlap with changed exporter or FX services/test at initial review. No ERP2, migrations, new UI, or production release.
- Acceptance: both Excel modes, USD/EUR/GBP/CAD/AUD/CNY, frozen and reference rates, missing rate error, split parent amount/FX, no financial changes and no external requests.
- Verification: focused logistics/finance tests and architecture baseline comparison; existing three frozen architecture inventory failures must not be widened or bypassed. CI required before merge; formal Production authorization separate.
