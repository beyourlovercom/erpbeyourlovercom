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
