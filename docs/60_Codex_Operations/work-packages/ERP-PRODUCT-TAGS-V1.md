# ERP Product Tags V1.0 — R0–R5 development work package

- Owner scope: product workbench fifth shortcut after 69 barcode, product submenu after weight evidence, Product360 four groups.
- Existing Products model, ProductService search/pagination, inventory reader, AuditRecorder, permissions and SyncOutbox are reused.
- Odoo-style internal tags: many-to-many, unique name, color, sequence, active flag. Canonical lifecycle is separate. Legacy null values must not infer saleability.
- R1–R4 code is a development candidate; tests and independent 007windows UAT not yet passed.
- R5 foundation records the current lifecycle decision and versioned product-sale outbox atomically. No queue consumer or scheduler is enabled by this change. HTTP adapter exposes a scoped exact-ID stock-status write with independent GET readback; no quantity, backorder, price or publish-state updates.
- R5 release blocker: verify Woo write permission and durable website stock-status protection, including managed-stock and backorder variants. Verify actual parent mapping for variation-only identities (existing external references do not store parent ID for each variation). Restore using the actual storefront inventory rule, not an invented threshold. Implement and test outbox worker, stale-intent rejection, retry, and restore only after those contracts are confirmed. No production API writes, credentials changes, or stock changes in this branch.
- Do not merge or deploy before R5 and R6 closure and separate R7 release gate.
