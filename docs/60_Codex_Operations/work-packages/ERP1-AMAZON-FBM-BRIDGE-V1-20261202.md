# ERP1 Amazon FBM Order Bridge V1 — 2026-12-02

Owner-approved R1–R5; no production deployment, merge, real external writes, or real customer data.
Baseline: 5bab4a78b6324e825fc1f06426a5ae16d8a8c260; independent worktree; branch feat/erp1-amazon-fbm-bridge-v1.
EXECUTION_PROVIDER: GPT_WEB (bounded format codec only); VERIFICATION_TIER: HIGH_RISK for eventual integration.
R1: strict FBM original report parser (TSV/CSV and normalized worksheet rows), group by original order number, retain order-item-id and quantity-to-ship, discard unused PII.
R2–R4: reuse OrderOmsBatchImport, OrderService, existing permissions/claims and cooperation partner identity. Must resolve numeric-tail collisions, partner/account-scoped SKU mapping and immutable item lineage across fulfillment children before enablement. Missing price is unknown, never assume zero sales; do not write fabricated revenue. No live dispatch.
R5: shipment confirmation TSV codec accepts explicitly verified item-level shipment rows only. Marketplace carrier codes, ship-from columns, actual handover evidence, split/replacement quantity reconciliation and repeat-export handling require integration and real template acceptance. Export never marks notification.
Official references: https://sellercentral.amazon.sg/help/hub/reference/external/G201723620 ; https://sellercentral.amazon.com/help/hub/reference/external/G641 ; https://developer-docs.amazon.com/sp-api/docs/report-type-values-order
Acceptance: synthetic tests for text formats, leading zeros, multiple items, duplicate line IDs, conflicting address, missing/invalid quantities, no invented price, unsafe export cells, exact shipment quantity. R6 partner original report and confirmation template remain pending; R7 Owner UAT, CI, separate merge/release gate.
Current package boundary: format codec and tests only; not an enabled ERP endpoint or full R1–R5 completion.
