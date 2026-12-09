# ERP Shipment Sync Recovery V1.0

Owner scope: R1–R5, ERP1 only. Add "已发货未同步" under /sync/orders, reuse the existing WooCommerce tracking/status outbound and full-order five-minute snapshot. No new scheduler, schema, fulfillment or dispatch flow.

- R1: discovery is sensitive to historical manual_sync state; existing progress projection may retain historical success evidence when the current Woo read lacks the matching Tracking.
- R2/R3: full-order index before pagination, only paid Woo customer orders with canonical completed status and actual complete original fulfillment. Compare current Tracking and remote status; fail closed on missing/expired snapshot and unavailable read. Exclude archived, unpaid, canceled/refunded and partially shipped orders. Conflicting tracking is visible but not overwritten. Use existing authorization/canary and failure risk-confirmation gates; recheck current payment, fulfillment and Woo facts before every write. Normal rows can be selected in batches; failed exceptions use existing single-order confirmation. Verified remote success removes the entry from the snapshot (or the next scheduled refresh if locked). Never reship.
- R4 local automated acceptance: 89 targeted PHP tests / 1028 assertions, 23 targeted Vue tests, frontend build and formatting PASS. Synthetic Woo gateway only; actual Production order counts and actual website writes are NOT tested or claimed.
- R5: exact-head CI, isolated Owner UAT, explicit production release and real-order verification remain required. Do not mark released or closed until actual evidence exists. No production mutation has been performed.

Owner UAT: on isolated synthetic data, open /sync/orders, toggle filter, check global total, search and pagination, select normal rows, verify excluded/blocked rows, and observe successful readback removal. Confirm no warehouse submission or shipping state rewrite.

## R5 production release receipt — CLOSED

Owner explicitly authorized direct ERP1 Production release for this bounded change, waiving separate Owner UAT. PR #1101, head b671cf0555ef1f96305dd96fdae376902be733cc, CI 6/6 PASS; merged main 616ea3781f0e251c70bfca69fbbc2d5c0be8060e.
- Actual previous release: erp1-unified-v11-pr1099-b9af44fb-20261209. New active release: erp1-shipment-sync-recovery-pr1101-616ea378-20261209. Rollback: rollback-before-pr1101-20261209. Exact scoped application delta and frontend build on the actual production source; no schema migrations.
- Existing recent SQL gzip verified; SHA256 1b0f3a6a02daefba08c8cf7bc6555430243c1e65e567874b65d1a6079cae5448. No duplicate DB backup required for this code-only release.
- Production health/login 200, protected sync routes 302 without authentication, public Sync/Orders asset byte parity, queue/shipout-batch/scheduler cwd new release PASS.
- 2026-12-09 11:30 Beijing time: real read-only Woo index result OK, 8645 active orders, 2933 inspection candidates, 92 recovery rows. Database/pagination totals 92, first page 20, five pages. Fresh remote recheck of all 92: 91 missing, 1 conflict.
- No manual production tracking write, no new shipment, no deliberate customer notification. Separate authenticated browser UAT waived, not claimed; actual write functionality covered by synthetic tests. Development and release scope closed; operators retain the normal approved action for recovery rows.
