# Warehouse Billing Center V1.0 — R1–R7

MorePlus first; no live deployment in this branch. Existing Finance / Order Costs links to the center.
- Independent append-only API observations, latest-as-of run, business month by OMS UTC shippedTime.
- Original warehouse invoice month is separate from transaction periods. Keep original bytes and SHA256; upload does not apply accounting.
- Export Invoice / Parcel Outbound / Storage / Shipping + Coverage, with Reconciliation for a selected official invoice. Unknown formal transaction fields blank. All identifiers strings.
- Compare exact unique tracking and outbound per fee category; flag inconsistent identity, duplicate transaction, differences, unconfirmed zero, missing coverage. API-only rows are contextual, not certified missing charges. Parcel Outbound includes potential packaging differences.
- Official billing evidence remains authoritative; ShipmentFreightEvidenceReader returns final bill, fresh exact OMS provisional fees, or unavailable. No automatic postings, wallet transactions or estimated fee policy in this branch.
- MorePlus API has limited historical visibility, no verified storage/financial transaction endpoint. Use archived monthly invoice as storage evidence, not independent API proof.

## R8 release checklist (not executed)
1. Review migrations, test MySQL, CI and browser UAT, backup, merge and deploy.
2. With authorized production configuration, enable ERP_MOREPLUS_BILLING_SYNC_ENABLED, perform one bounded sync and readback. Enable ERP_MOREPLUS_BILLING_SCHEDULE_ENABLED only after live acceptance (30-minute schedule).
3. Run warehouse-billing:archive-existing-moreplus with an active authorized finance user ID, confirm all archived originals hash match; investigate any missing originals. No accounting re-application.
4. Verify month picker, original download, API snapshot export, exact identity match, difference indicators and finance source labels; rollback/disable gates on anomaly.
5. Provide staff guide. No customer balance or order-state changes.
