# BYL Ticket OS V1.0 — T0–T9 independent development

Status: partial foundation, draft only, no production deployment or real mail. Base 721d290634f4bba2f09a8f73deffc38bf78cf77b (ERP1 only). This is not T0–T9 completion. No Astra Max review was performed.

## Reuse and boundaries

- Extend SupportTicket / SupportTicketService / CustomerSupportTicketController / existing customer support views; preserve TKT identifiers and state/audit.
- Existing orders, order_items, shipments, warehouse identities, ReplacementFulfillmentService, originalFulfillmentChildren and ActualShipmentCostSummary remain authoritative. No new fulfillment/dispatch, payment or finance writes.
- Mail Center draft #1185 (observed head d04f8c413342f50658483cbae3f13c499bfa650b) provides isolated M1 foundation, not authenticated HTTP. Consumer port is provisional; no runtime binding to MockMailThreadReader. No EDM/IMAP/SMTP/credential/body/attachment storage in Support. The final contract must be jointly agreed.
- Existing V1.2 HTML is the UI requirement, not production implementation. No Zammad dependency in this draft.
- ERP1 canonical permission system and audit; no grants, routes or navigation changes in this draft. Review role/resource scope before exposing endpoints.

## Delivered foundation

- Additive migration: order links, diagnosis records, scoped mailbox/thread references. No second ticket master table.
- TicketOrderLinkService: explicit same-known-customer association, existing permission gates, transactional idempotency, audit. Unknown/missing customer resolution and unbinding remain open. No route exposed.
- ClaimAmount: integer minor-unit arithmetic for single currency; separates requested, confirmed, received, confirmed outstanding and unconfirmed. Caller must independently verify currency/exponent, actual costs, recovery and no overlap; no ledger posting.
- LostParcelEvidence: reads canonical original shipment, checks replacement reason and exact origin, rejects missing/ambiguous evidence and cross-family linkage. Non-empty reference is not independently verified loss; must not serve as sole formal claim eligibility. Original warehouse/tracking remains separate from replacement.
- MockMailThreadReader checks exact synthetic actor/mailbox/thread grants. Production authorization, read/compose/send and resilience are not implemented.

## Remaining stages and release gates

T0: initial main and parallel PR review done; actual runtime baseline, complete AGENTS/related scope review and independent architecture review open.
T1: schema foundation only; canonical lifecycle, multi-item diagnosis, claim and ledger state transitions, migrations on MySQL and historical deletion compatibility open.
T2: full Chinese Vue/Inertia workbench and common grid/nav integration open.
T3: same-customer link service done in isolation; order detail bidirectional UI, authorized customer resolution, SKU and full fulfillment links open.
T4: diagnosis table only; classified symptoms/root cause/evidence and responsibility review, product sales cohort denominator open.
T5: amount arithmetic only; factory identity from verified source, cost evidence and deduplication, claim persistence/approval/settlement open.
T6: original parcel evidence resolver only; loss verification, immutable snapshot, exact-once claim key, deadlines and warehouse-scoped export open.
T7: reports, XLSX/CSV injection prevention, separate new/settled cohorts, historical carry and settlement snapshots open.
T8: limited service tests only; actual HTTP authorization, resource isolation, role grants, browser UAT, tutorial and security review open.
T9: consumer port/mock unit test only; Mail Center joint versioned contract and failure tests open.
T10–T11: real Mail Center integration and joint release intentionally out of scope until separate verified mail readiness/Owner release approval.

Design requirements: independent customer ticket and claim status; pending diagnosis is not factory liability. One original parcel claim identity independent of replacement warehouse; disputed/unknown claims excluded from formal external reports. Factory/vendor, warehouse and carrier liability separate. Currency-native actual amounts, exact source cost IDs, allocation caps and ledger event IDs prevent double recovery; ERP Finance owns actual receipts/offsets. Week/month date boundaries Beijing timezone; per-currency balances and month-end snapshots; external exports whitelist recipient fields and exclude other warehouses, unnecessary customer data and internal margin. No automatic external sending, shipment, refund or deduction.

## Verification so far

Local China Mac isolated worktree; PHP 8.3.32, PHPUnit 12.5.33, sqlite memory tests. Combined new foundation tests and existing SupportIntegrationTest: 20 tests / 94 assertions PASS. Initial old HTTP regression failed because Vite manifest absent; first build using older copied node_modules lacked ag-grid-vue3. After npm ci from lockfile, build and workspace tabs check passed and existing seven Support tests passed. npm reported 14 vulnerabilities (6 moderate, 5 high, 3 critical); no unrelated dependency updates performed, must triage before production. No CI or browser UAT evidence yet. No production data, credential, service or main change.

## Batch A — T1–T4 workbench increment (2026-12-14)

The previous foundation status above is historical. New code now provides a default-OFF ERP-native workspace at /ticket-os, with a paginated workbench, manual creation, canonical SupportTicketService state/assignment edits, exact same-customer order link, order-context creation, reverse navigation from Order detail, immutable internal notes, categorized diagnosis and cumulative diagnosis-event counts. ERP customer/order read permissions are required; customer operate permission is required for writes. Only authorized customer business orders and their valid derived fulfillment orders are exposed. No mail or claims UI execution.

Confirmed responsibility requires recorded cause and evidence reference; references are operator-provided assertions, not independently verified evidence. Product diagnosis is bound only to a linked authorized order item. Quality totals count diagnosis events (including repeated investigations), not unique incidents or verified sales-based failure rate. The view explicitly discloses this. Remaining Batch A scope: full V1.2 fidelity/common grid preferences, secure unbound-ticket customer verification and relinking/unlinking, bounded attachments, full issue identity and sales denominators, effective correction/supersession semantics, full role review and illustrated guide. T1–T4 are not final PASS. Factory and warehouse claims remain Batch B; date-filtered exports and actual finance evidence remain Batch C. Keep feature flag false in production; no new roles granted. Before enabling, verify existing record-retention/deletion implications of restrictive FKs, and MySQL on exact head.

Local verification: 30 focused PHP tests / 204 assertions passed, covering existing support behavior, new HTTP endpoints, exact order detail reverse link, RBAC and schema/index and header standards. Vue typecheck and Vite/workspace tab bundle build passed. Dedicated disposable real Chrome suite (BYL_E2E_BROWSER=chrome BYL_E2E_SUITE=ticket-os npm run test:e2e) passed 2/2 on third attempt, after precise status accessibility label and scoped heading selector fixes. Browser created ticket, recorded cause and responsibility, wrote note, resolved and reloaded ticket, displayed diagnosis summary, denied unauthorized user. Disposable runtime cleanup PASS. Two earlier browser attempts failed on locators; not claimed as pass. Baseline comparison at 301fd5bbe94e88d1aa9412c2aaf144c5e7d106c9 reproduces LocalAdminBypass no-HTTP-request failure and three frozen architecture snapshot failures; no modification to frozen checks. Snapshot changes from this feature require coordinated review before release. Dependency advisories from previous batch remain open. Lifecycle registry now declares growth, retention, recovery; destructive migration down is refused on populated tables. New CI must verify exact new head. No production modification, real mail or finance action. No Astra Max review.
