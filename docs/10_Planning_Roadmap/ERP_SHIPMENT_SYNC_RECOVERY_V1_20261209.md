# ERP Shipment Sync Recovery V1.0

Owner scope: R1–R5, ERP1 only. Add "已发货未同步" under /sync/orders, reuse the existing WooCommerce tracking/status outbound and full-order five-minute snapshot. No new scheduler, schema, fulfillment or dispatch flow.

- R1: discovery is sensitive to historical manual_sync state; existing progress projection may retain historical success evidence when the current Woo read lacks the matching Tracking.
- R2/R3: full-order index before pagination, only paid Woo customer orders with canonical completed status and actual complete original fulfillment. Compare current Tracking and remote status; fail closed on missing/expired snapshot and unavailable read. Exclude archived, unpaid, canceled/refunded and partially shipped orders. Conflicting tracking is visible but not overwritten. Use existing authorization/canary and failure risk-confirmation gates; recheck current payment, fulfillment and Woo facts before every write. Normal rows can be selected in batches; failed exceptions use existing single-order confirmation. Verified remote success removes the entry from the snapshot (or the next scheduled refresh if locked). Never reship.
- R4 local automated acceptance: 89 targeted PHP tests / 1028 assertions, 23 targeted Vue tests, frontend build and formatting PASS. Synthetic Woo gateway only; actual Production order counts and actual website writes are NOT tested or claimed.
- R5: exact-head CI, isolated Owner UAT, explicit production release and real-order verification remain required. Do not mark released or closed until actual evidence exists. No production mutation has been performed.

Owner UAT: on isolated synthetic data, open /sync/orders, toggle filter, check global total, search and pagination, select normal rows, verify excluded/blocked rows, and observe successful readback removal. Confirm no warehouse submission or shipping state rewrite.
