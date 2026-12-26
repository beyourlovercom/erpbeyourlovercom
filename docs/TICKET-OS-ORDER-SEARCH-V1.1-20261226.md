# Ticket OS V1.1 — Order search and association (2026-12-26)

## Scope
R1–R4 incrementally reuse SupportTicket, support_ticket_order_links, mail_business_links, Workbench, Mail Center, and order quick view. No migration, new business table, changes to ticket titles, or historical backfill. Production changes require separate approval.

- Workbench q searches the original ticket number, subject, customer, and authorized front/ERP/internal order references, including split/replacement family references. Existing pagination and status filters remain. Exact writes still validate order identity and permission; search results never create links.
- Order selection supports literal partial number, customer/address email and actual shipment/attempt tracking. The search is a read-only POST to avoid logging email search terms in URLs. Parent order is the default for new tickets; the detail picker can select an existing derivative. One order can have multiple tickets; a ticket keeps its existing authorized family/customer constraint.
- From an order-context entry, create with that order preselected. From a known Support inbox email, one explicitly linked authorized order is selected; multiple require human choice. A no-order ticket is allowed; explicit unbound Support-mail origin has a durable provenance marker and mail link, and only the existing authorized Support actor can see the mail. An already-linked email cannot silently discard its order. No subject/email fuzzy auto-binding. No retry, sending, or warehouse operations.
- Ticket links to the existing order detail/quick view and exactly authorized original mail workspace. The mail detail route rechecks mailbox/message access, including messages outside the current list; absence remains a visible retrieval failure. Old mail is not re-synced.
- Existing valid ticket/order association is retained after renaming, and neither historical order nor ticket identities are modified.

## Validation
Pre-change readonly production baseline: 9 tickets, 8 linked, 1 unbound; 5 linked tickets had a front order number absent from the title. Tests use disposable SQLite, synthetic users/orders/mail and isolated Chrome. CI covers MySQL and real browser. No production database, mailbox or shipment writes were performed.
Rollback: revert code/assets to previous release; no migration rollback. Existing newly created unbound mail ticket remains a normal manual ticket and its explicit mail association remains intact; older UI may not show the unbound mail projection until V1.1 restored. Do not delete or re-create any ticket to roll back.
