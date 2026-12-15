# ERP1 production UI cleanup standard（Owner approved 2026-12-15）

**Rule ID: ERP1_TEMPORARY_TEST_UI_RETIREMENT_V1.** After acceptance of a temporary employee-facing test module, remove its production page controls and retire its dedicated HTTP test endpoints; preserve automated regression tests, historical evidence, and normal business functions. Do not retain operator-specific test downloads on normal business pages or imply that removal constitutes physical print acceptance.

---

# OWNER-FROZEN ERP1 Native Content Publishing Rules V1.1（2026-12-15）

**Rule ID: ERP1_NATIVE_CONTENT_PUBLISHING_RULES_V11.** Owner-approved permanent editorial rules for the ERP1 native WordPress publishing workflow. Reuse the canonical Google Docs importer, WordPress native gateway, publication decision route, receipt and scheduler. Categories must match existing terms; support comma-separated multiple categories with verified site-scoped aliases, never automatically create categories. Tags: reuse uniquely matched existing terms; after complete successful lookup confirms absence, allow native tag creation, verify exact tag identity and deduplicate, including WordPress term_exists concurrent receipts. Failed or ambiguous lookup must not be interpreted as absence. Persist the existing irreversible-attempt marker before any remote mutation and record verified tag IDs. Never retry uncertain writes or delete shared tags as compensation. New nonduplicate articles automatically schedule through the existing workflow for the next California 18:00 slot; duplicate articles require the existing review workflow, never automatic overwrite. Write only SEO fields supplied by Google Docs and verify readback; preserve original content and image ordering, with existing safe rendering/import constraints. No new credential, plugin, database schema or parallel scheduler. Synthetic tests, CI, deployment, actual production write acceptance and activation are distinct gates; do not activate before real acceptance. Native driver only; existing Andy Core adapter remains unchanged.

---

# ERP1 illustrated manual delivery（Owner approved 2026-12-10, Issue #1118）

**Rule ID: ERP1_ILLUSTRATED_MANUAL_DELIVERY_V1.** Reuse the canonical Guides module. For new employee-facing series or materially changed workflows, version the practical Markdown source and synthetic-data screenshots in this repository; update the affected article and contextual help links. Do not copy real customer data, credentials or sensitive financial records into screenshots. Preserve existing RBAC; a contextual permission must not grant access to unrelated guides. Publish only verified current behavior, via the audited Guides service under an authorized manager, with duplicate-slug and manual-edit safeguards. Source commit, CI, real isolated browser UAT, production article publish/readback, image loading and contextual link checks are separate gates. Do not close the feature/tutorial work while any required tutorial production gate is missing. Existing production data and independent ERP instances remain unchanged during development. See #1118.

---

# OWNER-FROZEN ERP1 TRACKING SYNC COMPATIBILITY V1.1（2026-12-10）

**Rule ID: ERP1_WOO_TRACKING_ORDER_IDENTITY_CARRIER_MASTER_V11.** Tracking writeback is identified by the canonical WooCommerce connection + original root order ID and actual shipment Tracking, not by product SKU or mandatory Woo line-item IDs. Human replacements, deleted or added gifts, split/composite SKUs and full replacement must never be blocked solely by missing, stale or already-bound product-line associations. Preserve trustworthy existing bindings as optional enrichment; if unavailable or rejected before any remote write, use an order-level AfterShip package without guessing IDs or overwriting other packages. Keep canonical payment, actual shipped facts, root/child linkage, protected remote states, genuine carrier/Tracking conflicts, archive scope, independent permissions, idempotency, and complete-family readback before Completed. Never modify website products, inventory, fulfillment or API credentials to recover Tracking. No automatic re-shipping.

The existing logistics carrier master owns editable AfterShip Slug; all Woo write/read paths use the same resolver. Retain historical names and aliases; seed only reliable mappings (Weship/纬狮 = 360lion; 德邦 = deppon; KingTrans/唐歌 = other pending a verified official counterpart). For unfamiliar carriers, check the official AfterShip directory and record its actual slug or explicitly use Others (other) when no reliable match exists. An unreviewed name uses other without blocking actual Tracking, but remains visibly pending directory review; never guess a carrier or reverse-map other into a particular company. No extra API credentials or carrier connections may be created by this workflow. Preserve already verified packages and never overwrite carrier conflicts automatically. ERP1 only. CI, isolated tests, schema backup, and actual production readback are distinct release gates.

---

# OWNER-FROZEN ERP1 UNIFIED ARCHITECTURE V1.0（2026-12-09）

**Rule ID: ERP1_UNIFIED_ARCHITECTURE_V1. Permanent reuse-first development rule.**

新增 ERP 功能前，必须先检查现有 UI 公共组件、业务服务及权限系统。有成熟实现的，直接复用；没有的，优先扩展现有公共能力。禁止无理由重复开发同类逻辑。

Apply to affected scope of fixes/upgrades as well. Before implementation identify existing UI, domain service and authorization entry points; reuse or extend them, and explain genuinely necessary new implementations in the ordinary work package/PR. Preserve existing module ownership: resources/js/Components and existing layouts/lib; app/Modules/<Module>/Application and existing domain/adapter boundaries; app/Modules/Identity canonical effective permissions with server-side data/resource scope. No duplicate canonical business rules, employee-name authorization, new parallel framework, blanket refactor, extra approval layer or unauthorized production changes. All existing Owner business priorities, manual-first, data integrity, payment, actual fulfillment, security, audit, CI/UAT and release gates remain authoritative. Test the affected paths and representative shared dependents, not unrelated modules. Adopt incrementally during normal ERP1 development. See [ERP1 Unified Architecture V1.0](docs/10_Planning_Roadmap/ERP1_UNIFIED_ARCHITECTURE_V1.md) for verified starting assets and ownership.

---

# ERP 官网订单准入与付款安全标准 V1.0（Owner 2026-12-07）

**Rule ID: ERP1_WOO_ORDER_ADMISSION_PAYMENT_SAFETY_V1 / OWNER-FROZEN / P0.**

- First admission: only a WooCommerce order whose current source status is exactly `processing` may create a new canonical ERP order through normal inbound sync, including automatic, manual and single-order entry paths. Other or unknown statuses must not create an order. Keep explicit historical recovery separate; no implicit bypass.
- Existing orders: continue synchronizing all source statuses using canonical provider identity, including cancellation, refund, pending, failure and hold. Do not globally filter the upstream incremental query to processing; a previously skipped order must be admitted when it later becomes processing. A normal admission skip is an auditable non-failure; preserve idempotency and checkpoint correctness.
- Payment safety: all WooCommerce customer orders must pass the existing canonical FulfillmentPaymentGate before allocation, warehouse review, fulfillment export, enqueue and actual external dispatch, including worker/retry and manual routes across all warehouses. Owner simplification 2026-12-08: derived fulfillment orders inherit the canonical root order payment evidence. Before a new dispatch, use current ERP-synchronized payment evidence and the existing WooOrderSyncHealthReader (30-minute schedule, 75-minute stale threshold). Disable new Woo customer dispatch if inbound sync is disabled, failed, or stale. No per-order live Woo API call. Retain all-status updates, non-Woo exemptions, and historical physical facts. Residual risk between successful sync ticks is accepted; never claim instantaneous refund protection. Keep ordinary authorized non-payment business warnings and existing legitimate non-Woo/KOL exemptions independent.
- Truthful history: do not delete previously imported orders, fabricate payment or authorize a new shipment. A verified physical shipment already made must remain a factual shipment record with independent payment exception and no false paid/completed Woo write. Distinguish recording an existing fact from authorizing a new dispatch.
- R10 acceptance must cover first admission by status, pending-to-processing transition, existing-order status changes, all warehouse dispatch paths and queued status changes, existing unpaid-order isolation and historical facts. Reuse existing payment service; no payment system redesign, credential changes or unrelated functionality. ERP1 only. This freeze records the approved standard; it is not implementation, UAT, or production release evidence.

---

# ERP1 工厂库存导入容错原则（Owner 2026-12-07）

Factory native workbook is the source of physical product identity. Do not equate different models or infer color-suffixed SKU aliases as canonical identities. On an individual SKU, material association or material-name identity mismatch, isolate that product, keep its existing ERP inventory quantity and reservations, record original source evidence and the Chinese warning, and continue all independently verified products after normal employee confirmation. Never reject a whole otherwise valid factory workbook because of ordinary per-product matching issues. Different textual descriptions of a consistently verified material are not by themselves a different physical SKU. Retain permissions, whole-file structure and quantity integrity, real concurrency/replay safeguards and independent 007/other warehouse stock. Full-snapshot absence rules remain distinct from explicit identity mismatches. Do not fabricate stock or approve other departments' goods. ERP1 only; isolated tests and separate production release gate remain mandatory.

---

# OWNER-FROZEN ERP1 B2B SHORT SHARES (2026-12-04)

**Rule ID: ERP1_B2B_SHORT_SHARE_V1.** Owner accepted fixed brand URLs /b2b/share/global (BYL) and /b2b/share/m (MOMONII), with unique editable lower-case dealer aliases (e.g. cy). A dealer alias is guessable and may be exposed only by explicit authorized configuration, with optional password and an explicit warning when unprotected. Passwords are hashed, never embedded in URLs, and must protect both the alias and legacy capability data/image access. Preserve existing legacy links, expiry, revocation and brand/customer scope; changing a slug does not silently rotate the existing token. Do not introduce external URL shorteners. Existing partner shares retain their legacy capability format. Additive migration requires verified production backup and separate release approval.

# OWNER-FROZEN ERP1 B2B V3 WORKBENCH (2026-12-04)

**Rule ID: ERP1_B2B_V3_INHERITANCE_AND_BRAND_SHARE.** Owner accepted the V3 interactive HTML proposal: B2B contains only 产品报价总表 and 经销商管理. BYL and MOMONII use independent brand tabs and separately scoped capability links. Standard prices have a single canonical product identity; workbook brand assignment is explicit and must not silently overwrite another brand, even if the ERP master brand differs. Reuse original XLS/XLSX archive, download and price-cell-only update exporters; never regenerate an Excel template. New dealer quotes default to dynamic all-product inheritance, including future published products; custom selection/exclusions and sparse SKU price overrides remain independent. Common ordering rules are inherited unless explicitly overridden. Existing snapshot quotes and links are preserved unless the owner explicitly converts them, and conversion must retain prior price/rule commitments. Authorized B2B staff confirm and publish directly. Partner fee review and other modules remain unchanged. No real price publication or production deployment without the separate release gate.

# OWNER-FROZEN ERP1 B2B DIRECT PUBLISH (2026-12-04)

**Rule ID: ERP1_B2B_DIRECT_PUBLISH_V1.** Authorized B2B operators are final business owners for standard product price books, dealer-specific quotations, workbook SKU mapping and price import, and product-detail B2B prices. Explicit confirmation publishes a validated version atomically without administrator or second-person approval. Keep permissions, SKU identity, stale-base/concurrency checks, immutable version history, actor audit, private share scope and revocation. No automatic publication of uploaded originals or existing pending drafts. Authorized book editors can confirm or discard legacy B2B pending versions. Partner dropshipping fee review, factory measurement/parameter approval, finance, and other modules remain unchanged. No ERP2 changes.

# OWNER-FROZEN ERP1 UNIVERSAL DASHBOARD ENTRY (2026-12-04)

**Rule ID: ERP1_UNIVERSAL_DASHBOARD_P0_V1.** Every authenticated active ERP1 account, including role-mode, custom-mode, roleless, existing and future users, must have access to `/dashboard` and the existing dashboard navigation item regardless of stored grants. Dashboard access cannot be revoked by editing a role or custom permissions. Default login lands on the dashboard; preserve authorized workspace resume and intended URLs. Guests and disabled accounts remain blocked. Dashboard data and business actions remain scoped to their existing module permissions; never grant finance, orders or other business rights through this rule. No ERP2 change or mass user updates.

# OWNER-APPROVED ERP1 MANUAL FIRST V3 — HIGHEST BUSINESS DESIGN P0 (2026-12-01)

## ERP1 最高业务原则（永久冻结，Owner 2026-12-04）

**分仓费用审核补充（Owner 2026-12-15）:** Once an authorized administrator approves the submitted fulfillment plan, changes in freight estimates, tariff versions, FX or estimate completeness are advisory evidence only. Never reject or require resubmission solely because of quote drift. Preserve the submitted cost snapshot and separate current estimate/difference evidence in the existing review audit. Applies to root and child reallocation reviews. Retain the independent permission, order identity, actual fulfillment, payment, concurrency and dispatch integrity constraints. Do not equate public references with invoices or actual costs.

**人工授权操作 > ERP 自动化业务规则。** This is the highest ERP1 business-design priority and applies to all modules, staff entry points, order types and warehouses. Authorized staff decisions and truthful recording of actual business facts take precedence over ordinary automated business rules. Warnings must remain warnings; once the applicable risk is acknowledged, execute the authorized local action. Do not introduce hidden downstream vetoes, including in domain services, nested transactions, hooks, listeners, accounting or inventory integrations.

**Mandatory fulfillment example:** An authorized employee recording an actual manually obtained tracking number and confirmed shipment must be able to save that fact even if warehouse push failed, FIFO sellable lots are missing, inventory aging/cost reconciliation is incomplete, or estimated stock is insufficient. A failure of ancillary FIFO/aging/cost accounting must not roll back an otherwise valid local shipment/tracking record; preserve the real unresolved accounting discrepancy for independent reconciliation and never fabricate inventory, costs or shipment facts. Apply to both direct fulfillment and exception/manual takeover, including K26112404-007 (order 8325, missing sellable FIFO lot). Recording facts does not authorize another external shipment.

Retain the independent authentication, permission, actual-data integrity, concurrency, explicit Owner policies and real external execution boundaries defined below. This is not a blanket bypass of security or transactional truth. Any ordinary business veto of authorized manual action is a P0 regression; future affected PRs must test the actual service/HTTP path, including ancillary failure and successful persistence. This freeze is documentation only, not implementation, CI/UAT PASS, production release or permission to mutate a live order.

Rule ID: ERP1_MANUAL_FIRST_P0_V3. ERP1 only. Owner explicitly requires returning business choice to employees: the original shared Tencent document workflow allowed staff to use judgment and advance orders; ERP must not make that workflow harder. Authorized, explicit human business decisions take precedence over automated recommendations, inferred business status, historical API errors, stale stock estimates, automatic allocation and ordinary business validation rules. Default ALLOW for valid local employee business actions; automated jobs do not inherit this override. ERP is a tool for execution, warning, accurate feedback and accountability, not the business decision maker.

**强制业务验收标准：人工业务判断优先，提醒归提醒，操作归操作；任何普通异常都不得永久卡住订单。** Across every active fulfillment warehouse, customer/cooperation/influencer/manual order type, root and original child, and all authorized staff workflows (save, allocate, reallocate, review, export, submit/recover, enter tracking, confirm actual shipment, synchronize), advisory business findings must not disable the button or return a permanent server-side business veto. Replace history-only, stale/inferred status, stock estimate and automatic recommendation vetoes with actionable Chinese warnings and an explicit operator decision. Allow corrections, local save, recovery, reassignment request and manual takeover even when provider APIs are unavailable. A cancelled/failed/unknown provider attempt is not a new business order. Retain the original identity and immutable history, record the actual employee and Beijing time, reason, before/after and real result; do not require Owner/GPT/developer/DB edits for routine recovery.

**Retained independent constraints, not business discretion:** authentication and role scope, valid data/identity and transactional integrity, actual payment/cancellation/shipment facts, protection against simultaneous duplicate requests, and provider-required payload/authorization and verified same-reference contract. Staff may correct facts through audited operations; never fabricate stock, successful submissions, shipping, payment, tracking or erase ledger history. Warehouse owns same-reference duplicate acceptance in its own system; staff reconcile real fulfillment across warehouses. Do not add another blanket ERP history-only duplicate ban, automatically re-POST ambiguous timeouts, or evade provider duplicate rejection with a replacement identity. Actual physical shipment stays truthful; legitimate extra shipment uses explicit existing replacement fulfillment flow. Independent Owner-set allocation cost review (all split orders, freight > USD 20 or unknown when enabled, according to current settings) and explicit manual hold remain in force until authorized decision; they are not ordinary automatic business vetoes. MorePlus actual API retry remains OFF (false/false/0) until separately verified and authorized. A provider-specific restriction on actual POST must not prevent local correction, reviewed routing request, manual reconciliation or verified manual shipment. No production release or actual order mutation is implied by a development approval.

This supersedes older ERP1 ordinary business vetoes, not the retained independent constraints. Do not mechanically delete every abort/validation or create a global bypass flag. Inventory shortfall may be acknowledged for planning; physical reservations/commit/accounting remain truthful. Missing required provider fields must be correctable, not silently fabricated. Every remaining hard constraint must be justified by one retained category, have actionable Chinese guidance and an authorized resolution path (or an explicit terminal fact). Apply consistently to UI, API, queue projections, imports, exports and background reconciliation; tests must prove the operator can progress after ordinary exceptions without weakening role, cost-review, ledger or external execution boundaries. Use the existing PR #1028 and M1–M7 plan in docs/10_Planning_Roadmap/ERP1_MANUAL_FULFILLMENT_FREEDOM_V2_20261201.md. Documentation alone is not implementation, CI, UAT or production PASS.

## 强制执行契约：人工确认风险后直接执行（Owner 2026-12-02）

For an authorized staff-initiated action, all ordinary business-risk findings are advisory. Show the actual Chinese risk, affected order/warehouse and available evidence; offer “取消” and “确认风险并执行”. Once the employee explicitly confirms the current risks for that exact action and order(s), the backend must execute the requested business operation without a second ordinary business veto, extra administrator/GPT approval, repeated confirmation, history-only lock or forced reset/replacement. This applies equally to manual shipment confirmation, website/tracking synchronization, warehouse submission/recovery, possible duplicate-order warnings, routing, review, export and local edits. Do not equate a confirmed warning with actual execution success. Surface actual provider acceptance/rejection and persist actor, Beijing time, action, acknowledged risks, order scope and real result. A prior warning may not silently reappear as a server 409 for the same acknowledged facts; only genuinely changed material facts may require fresh confirmation. Background/automatic jobs must never self-confirm on behalf of staff.

This is a business-risk confirmation, not a universal permission or integrity bypass. Retain previously defined independent role, payment, cost review and explicit hold policies, transactional integrity, actual shipment facts, current in-flight concurrency protection and provider-required payload/authorization/verified contract. Possible duplication inferred by ERP history is a warning; actual external acceptance/rejection is a fact, not a local veto. Staff must have a usable local correction/manual fulfillment path even if an external request cannot be sent. MorePlus real API retry remains OFF pending separate verification and authorization. Never claim a request was sent or accepted when it was not.


---

# OWNER-APPROVED ERP1 MANUAL FULFILLMENT FREEDOM V2 P0 (2026-12-01)

Rule ID: ERP1_MANUAL_FULFILLMENT_FREEDOM_P0_V2. ERP1 is the sole target. An authorized employee owns the business decision to correct address, restore review, explicitly submit an eligible original order, transfer warehouse or manually fulfill. The warehouse owns its actual acceptance and same-reference duplicate result; ERP must surface that result in actionable Chinese, preserve history, and reconcile it with the existing business order. A historical API attempt, old OMS reference, local pre-CREATE skip or previous error by itself must not permanently remove all employee recovery actions. Do not require GPT, DB repair, archival or a replacement business order to recover from an API failure. Preserve original root/child identity, inventory, accounting, SKU and audit links.

Supersedes older history-only recovery vetoes, NOT independent permissions, payment, allocation cost review, physical shipment facts, verified SKU/stock contracts, concurrency, or provider-specific execution authorization. A current request in progress retains an atomic submission claim. A warehouse-confirmed existing order is reconciled, not silently recreated. Unknown external outcomes retain a visible reconciliation action; do not assume all providers offer indefinite idempotency or that a duplicate rejection covers other warehouses. Explicit staff recovery must follow each provider's verified same-reference contract; no automatic re-POST on timeout, no artificial new business identity or reference to evade a duplicate response. An explicit warehouse transfer must record staff's reconciliation and preserve past attempts, release only unconsumed reservations, and obtain independent target approval. Manual takeover and local corrective actions must remain available even if an API is down. MorePlus real API retry remains OFF (false/false/0) pending separate contract validation and Owner authorization; first-submit and verified cross-warehouse flows remain independent. No production release or live order mutation without applicable gates. See docs/10_Planning_Roadmap/ERP1_MANUAL_FULFILLMENT_FREEDOM_V2_20261201.md.

---

# OWNER-APPROVED ERP1 WAREHOUSE CODE STANDARD P0 (2026-12-01)

ERP1 only: warehouse master code is canonical uppercase (US-LA, US-NY, US-SM, US-AMZ, DE, CA, FACTORY, TINGON, 007); URL slug remains lowercase and warehouse ID is immutable. Normalize warehouse code on write before uniqueness validation; do not lowercase code together with slug. Display the Chinese warehouse name, never substitute a known warehouse code. Preserve external provider IDs and raw historical evidence. Any identity correction must retain order/shipment/stock/review/provider references, pass warehouse, inventory, logistics and rate regressions, and require verified backup, CI, Owner UAT and production release gates. No external dispatch during migration.

---

# OWNER-FROZEN ERP1 BUSINESS ORDER IDENTITY / MANUAL EXCEPTION TAKEOVER P0 (2026-12-01)

Rule ID: ERP1_EXCEPTION_MANUAL_TAKEOVER_P0_V1. ERP manages business orders; an API is only a fulfillment tool. API failure must never change the business order identity or lifecycle. ERP1 only. This supersedes the prior requirement to reset allocation and create a new child identity solely to retry an API failure. Preserve original order ID/number, allocation, line items, inventory and accounting linkage, every historical OMS ID and immutable attempt. A/B/C child orders remain reserved for genuine split, reallocation or replacement business events, not API retries. Independent explicit business withdrawal/archive policies remain valid but must never be invoked as a workaround for failed provider dispatch.

Authorized logistics staff may explicitly take over an exception, manually create/reconcile a warehouse order, enter verified tracking or explicitly request a retry on the same business order. Use a distinct provider attempt/reference only when required by the provider contract, never a new ERP business order. Manual takeover must stop automatic external creates; historical cancellation/readback must not override newer verified fulfillment. Unknown remote outcomes require reconciliation before any additional actual dispatch. Preserve authentication, effective permissions, audit, concurrency/idempotency, verified physical shipment and duplicate prevention. Do not fabricate success or bulk archive/mutate existing exceptions. No real external POST, migration or Production deployment before separate Owner release/real-data gates. See docs/10_Planning_Roadmap/ERP1_EXCEPTION_MANUAL_TAKEOVER_V1_20261201.md. Documentation alone is not implementation or UAT PASS.

Owner-approved split release (2026-12-01): local manual takeover and verified manual shipment have an independent acceptance/release gate and must never require provider read availability, retry contract approval or retry execution flags. ShipOut retry remains OFF by default (SHIPOUT_PRODUCTION_RETRY_ENABLED=false, SHIPOUT_PRODUCTION_RETRY_CONTRACT_VERIFIED=false, SHIPOUT_PRODUCTION_RETRY_CANARY_ORDER_ID=0). Release of the local workflow does not authorize a new provider POST. Live retry requires separate provider contract evidence, exact canary and explicit Owner authorization.

---

# OWNER-APPROVED ERP1 MANUAL BUSINESS SAVE PRIORITY P0 (2026-12-01)

Explicit direct saves by authorized staff have highest precedence over automatic business defaults, synchronization, derived values and ordinary business locks. Persist the actual submitted valid value; never silently discard it or return false success. In the inventory display-name domain, manual names (including explicit clearing) take precedence over factory-source names regardless of selected material version or catalogue activation. Preserve raw material evidence, physical identity, stock, audit, authentication, role permissions, data integrity and independent external dispatch/payment safety gates. Automatic refresh/import must not overwrite an explicit manual name. This rule is ERP1-only; do not weaken independent safety gates or treat documentation as completed implementation.

---

# OWNER-APPROVED ERP1 OPERATIONAL ERROR VISIBILITY P0 (2026-11-30)

Every business failure, validation rejection, asynchronous provider failure, skipped record, partial batch failure, and uncertain result must remain visible to the responsible employee in the business context and persistent record where applicable. Show actionable Chinese explanation, affected order/SKU/field or warehouse, and stable diagnostic code; preserve actual provider status and safely classified reason, do not replace known reasons with generic messages, and never expose secrets, customer PII or unsanitized provider payloads. Unknown reasons must be explicitly identified with diagnostic code and verification path; never present an API ACK as fulfillment success. For cancelled MorePlus root orders, allow explicit operator preparation only after fresh signed OMS proof of cancellation and no outbound/tracking evidence, preserve immutable old attempts and original business identity under ERP1_EXCEPTION_MANUAL_TAKEOVER_P0_V1; explicit retry uses a separate provider attempt only after independent approval. Local manual takeover does not depend on provider read availability; no automatic external re-POST and no whole-family retry of split orders. Keep ERP1 only, permissions, isolation, revision fencing and separate production release / real-order gates.

---

# OWNER-APPROVED ERP1 OVERSEAS INVENTORY / FULFILLMENT / FINANCIAL AGE SEPARATION (2026-11-30)

For every overseas warehouse, verified physical/provider-available stock is independent of dated FIFO lots, unknown inbound dates, aging accruals and historical consumption reconciliation. Missing or disputed lot age must remain visible as a financial reconciliation issue, never subtract from otherwise verified fulfillment stock or prevent authoritative physical stock synchronization. Keep warehouse/SKU scope, signed complete provider reads, per-SKU identity isolation, freshness, real provider holds, ERP reservations, permissions, warehouse review and duplicate-dispatch safeguards. No synthetic dates, no historical fee/lot rewrite, no automatic release of unverified or duplicate stock. The US-SM live inventory apply path must use the shared authoritative physical service, not legacy FIFO apply; DE retains its independent physical proof and separately reported financial status. Other warehouse adapters retain their verified provider contracts. ERP1 only; no ERP2 release. Require actual service and reservation tests and Owner UAT/production release gates.

---

# OWNER-FROZEN ERP1 MANUAL ALLOCATION WITHDRAWAL V1.1 (2026-11-30)

An authorized, explicitly confirmed withdrawal of an allocated root order must return it to pending allocation regardless of historical logistics status, tracking, provider submission/queue, procurement, replacement or committed stock. Do not use these as withdrawal vetoes. Preserve actual historical fulfillment, warehouse/OMS evidence, financial records and committed stock; release only reserved stock, retire queued local dispatch and archive old children without reusing their identifiers. A previously used root dispatch identity must remain retired and a fresh fulfillment identity must be used even for a single new warehouse. Reset is ERP-local, not proof of remote cancellation, not permission to auto-retry a provider write and not a bypass of actual dispatch authorization. Staff must reconcile prior physical shipments before dispatching again. Keep permission, explicit confirmation, revision/concurrency checks, atomic rollback, and independent actual-dispatch validation. ERP1 only.

---

# ERP1 仓库 SKU 唯一事实来源原则（P0，Owner 2026-12-04）

Use the existing verified `product_warehouse_skus` and shared `WarehouseFinalSkuResolver` for physical warehouse identity: product ID + warehouse -> physical SKU; warehouse + exact physical SKU -> product ID. In strict production, inventory reads and applies, allocation, preflight, API and Excel must not infer identity from global aliases, stale order snapshots or fuzzy spelling. Preserve canonical product IDs/SKUs, historical shipments and actual provider attempts; never sum superseded and current physical SKU rows or let an old zero overwrite a verified current SKU. Updating one mapping applies to all unsent existing and future orders without editing their product identity. Reuse existing bulk restock/review for historical local stockouts; actual provider attempts and unresolved order facts remain independently protected. Physical quantities come from signed warehouse reads, never fabricated. Keep P0 manual authority for recording real shipment facts, and exact provider validation for new external creates.

# OWNER-FROZEN ERP1 MANUAL FULFILLMENT PRODUCT STATUS (2026-11-30)

Product catalogue activation, storefront visibility and SKU matrix hiding are not fulfillment authorization. For explicitly selected existing products, ERP1 must allow allocation, replacement, gift selection, export and shipment regardless of product is_active. Factory uses the selected canonical physical SKU (or verified factory override) and staff determine actual stock/dispatch. Do not reactivate products to make orders eligible. Retain actual SKU identity, warehouse-specific verified mapping for external providers, permissions, duplicate-dispatch safeguards and independent provider/stock checks. Do not fabricate mappings or provider stock. ERP1 only; production release gates remain in force.

---

# OWNER-APPROVED ERP1 LOGISTICS QUEUE INTEGRITY P0 (2026-11-28)

Keep Liang/Dede's logistics authority; a staff label is not proof of warehouse approval, OMS receipt, or actual shipment. Every eligible unfinished fulfillment must have an actionable operational queue or a visible, non-dispatchable reconciliation exception; “All orders” is never the only place to find it. Overseas review, shortage, pending, issued, shipped and exceptions must share mutually exclusive predicates with counters/export. Explicit Sending cannot bypass current-warehouse approval, confirmed shortage or real provider attempt/receipt. Provider-confirmed orders go to issued (not re-create); failures and conflicting/uncertain evidence go to exceptions (not auto-retry). Respect the existing Vita allocation, split-parent, return, domestic freeze and provider safety contracts. Do not fabricate approval, delete attempt history, or perform external writes to restore list membership. Require isolated regressions covering each warehouse, staff status changes, real review gates, successful/failed/uncertain OMS attempts, queue coverage/overlap, and no duplicate dispatch. ERP1 only; separate production and real-order authorization gates remain in force.

---

# OWNER-FROZEN ERP1 BUSINESS API CAPACITY STANDARD (2026-11-27)

Normal authenticated employee workflows must not be artificially limited to a few requests per minute. Default internal business HTTP throttling, if needed, is at least 100 requests/minute per authenticated account per independent action; do not share one counter across preview, submit, polling or different workflows. A 100-order selected logistics batch is a normal business operation, not abuse. Keep the approved batch size and queue-based processing, order-level idempotency, OMS duplicate verification, permissions, warehouse-specific provider limits, expensive-job concurrency locks and security/authentication limits. Stop polling invalid/inaccessible batches; do not auto-retry an uncertain provider write. ERP1 only; no ERP2 deployment.

---

# OWNER-FROZEN ERP RELEASE LOG AND RISK-BASED BACKUP (2026-11-26)

**Mandatory for ERP1.** Each verified release must be recorded in the single canonical Markdown file `resources/content/changelog/erp-changelog.md`. Add a dated section (`## YYYY-MM-DD`, Beijing date; append to an existing same-date section), concise Chinese user-facing changes grouped by module, and actual ERP1 release scope. Do not label merged-only, candidate-only or pending UAT work as released. Preserve prior entries; no database-backed changelog editor. Synchronize the committed Markdown to the affected runtime and verify the read-only `/settings/changelog` page; later content changes require no frontend rebuild.

Routine low-risk and normal releases do not require a new database backup by default. Assess actual data impact, not the name of the feature. Schema changes, migrations, destructive or mass historical writes require a verified pre-change database backup. For other high-impact business changes assess risk explicitly. Use ERP's authorized two-stage backup entry when needed; confirm file integrity and timestamp, without requiring download. Preserve CI, authorization, rollback and readback gates; never bypass a blocked security action.

---

# OWNER-FROZEN ERP1 PRODUCT CATALOG EXCLUSION (2026-11-27)

All SKUs starting with 00W (case-insensitive, trimmed, including bundles starting with 00W) are excluded from ERP1 business product catalog and WooCommerce product synchronization (full, incremental, single, CSV bootstrap). Never recreate them from website product sync. Preserve historical and pending order identities; retire referenced products rather than deleting their business references. ERP1 only; do not modify WWW or ERP2.

# HIGHEST OWNER-FROZEN ERP1 ONLY RELEASE (2026-11-27)

Owner directive (2026-12-08): ERP1 is the sole business development and production release target. The retired parallel frontend environment must not be provisioned, deployed, or restored. ERP V4 native UI improvements in ERP1 and isolated backup/restore acceptance remain permitted. Preserve ERP1 business contracts and existing release gates.

# HIGHEST OWNER-FROZEN ERP GLOBAL SKU ISOLATION P0 V2 (2026-11-26)

**Rule ID: ERP_GLOBAL_SKU_ISOLATION_P0 · OWNER APPROVED · MANDATORY for ERP1 and every existing/future warehouse and provider.** This supplements and enforces the 2026-11-15 global SKU stock gate (#782/#783). One SKU-specific exception must not block unrelated healthy SKUs/orders in the same warehouse or other warehouses. Warehouse/provider-specific code MUST reuse the global per-SKU decision contract; do not introduce conflicting all-or-nothing SKU validation.

**Mandatory behavior:** unknown zero-stock and positive-stock SKU identities are individually quarantined, audited and never applied as verified inventory or used for dispatch; healthy independently verified rows remain eligible. Each order checks all and only its own required SKU/warehouse pairs atomically, with fresh trusted provider stock, verified identity, reservations, permissions, review, channel and duplicate-prevention gates. Preserve prior valid stock history but do not treat quarantined/stale stock as dispatchable. Never invent product identities, bypass external write authorization or weaken whole-source integrity checks. An unauthentic, inaccessible, incomplete, truncated or invalid provider response (including invalid totals or untrusted source identity) must fail closed for the affected source; other independent warehouses remain unaffected.

**MANDATORY CI / release gate:** Every change affecting inventory, SKU identity, warehouses, allocation, provider sync, shipment, reshipment or outbound API MUST add/run regression coverage on the exact PR head: unrelated unmatched zero and positive SKU cannot block healthy order; affected SKU and multi-item order with one invalid item are blocked; healthy independently verified rows can apply while quarantine is preserved; stale/invalid/incomplete provider response blocks that source; one warehouse failure does not block another; existing OMS order cannot be created again. Test actual provider-specific entry points including DE authoritative physical sync and live outbound preflight, not only a shared helper. A test that expects an unrelated SKU to abort all valid stock writes is a P0 regression, not a valid acceptance criterion. Missing or failed evidence = P0 FAIL; no merge/release. Enforce with shared decision contract and mandatory CI in the remediation work package; documentation alone does not establish that automated enforcement exists. Production deployment and real order writes retain separate Owner gates.

**Incident evidence:** DE/Hannover service introduced by commit 3f571537 (PR #844 lineage) reintroduced full-warehouse abort despite the global gate being enabled; snapshot #43 contained unmatched zero-stock BV339A and VA643A, blocking otherwise eligible orders 8198 and 8336. Fix root rule, not individual SKU exclusions. Canonical details: docs/60_Codex_Operations/ERP_GLOBAL_SKU_STOCK_GATE_V1_20261115.md.

---

# HIGHEST OWNER-FROZEN LOCAL / UAT LOGIN STANDARD (2026-11-25)

**Rule ID: OWNER_UAT_UNIFIED_LOGIN_P0 · OWNER APPROVED · MANDATORY across projects and agents.**

Every Owner-facing, isolated Local/Dev/UAT acceptance environment must support the same synthetic test administrator login: username **admin**, password **password**. Do not hand the Owner randomized test credentials or require a separate login identity for each acceptance URL. Provision the account before handoff, verify actual authentication and target pages, and proactively leave the relevant pages open for review. Internal automated test fixtures may retain randomly generated accounts and credentials.

This standard is exclusively for verified isolated, non-public test environments (local machine or access-controlled private network), with no Production database, real customer records, live provider credentials or outbound real OMS/Woo/payment/email writes. Never enable this predictable credential on a public-facing or Production system, on shared real-data staging, or as an authentication bypass. Public Dev access requires a separate independent access-control gate; if isolation or safe access cannot be verified, report BLOCKED rather than weakening authentication. Do not alter real employee accounts or expose real secrets. Preserve all existing release, permissions, UAT and device-selection gates.

Before handing off an acceptance URL, explicitly verify the unified login; do not declare Owner UAT PASS without Owner acceptance. This is the highest-priority Owner-facing acceptance credential rule, subject to the above isolation and security boundaries.

---

# HIGHEST OWNER-FROZEN ERP WORKSPACE TABS P0 (2026-11-12)

**Rule ID: `BYL_ERP_WORKSPACE_TABS_P0_FROZEN` / OWNER APPROVED.** ERP V4 navigation tabs are a permanent, all-authenticated-user default-on Production feature. Preserve **30 navigation tabs, 3 pinned tabs**, the existing hot-cache behavior and per-user `?erp_v4_tabs=0` emergency session opt-out. Subsequent Grid, ERP, KOL, logistics, frontend styling or asset-only releases MUST NOT disable/replace the workspace tab system.

**MANDATORY RELEASE GATE:** Every Production candidate MUST build with `npm run build` (which includes the post-bundle verifier), automatically embedding `VITE_ERP_WORKSPACE_TABS=1`, `VITE_ERP_WORKSPACE_CANARY_IDS=*`, `VITE_ERP_WORKSPACE_DEFAULT_ON=1` in `vite.config.js` and failing at Vite `generateBundle` if the Tab component is tree-shaken. Independently run `node ops/production/verify-workspace-tabs-build.mjs` on the FINAL candidate's `public/build` BEFORE switching the Production symlink, and after switch confirm the active hashed `AuthenticatedLayout` JS is served with HTTP 200 and still contains `erp_v4_tabs`. No exceptions for surgical overlay or rebuilt-assets-only releases; copying an older build with tabs OFF is also forbidden. The always-on GitHub `ERP Workspace Tabs P0 Protection` workflow must PASS for PRs. Any regression is a BLOCK, not a reason to roll back this frozen feature. Intentional global disable requires NEW explicit Owner authorization; browser session opt-out remains supported.

# REPOSITORY EXECUTION GOVERNANCE GATE

Before any formal task, read:

- `AI/EXECUTION_ROLE_MODEL.md`
- `AI/REPOSITORY_MANIFEST.md`
- `AI/LARGE_PROJECT_EXECUTION_STANDARD.md`
- `AI/PARALLEL_WORK_EXECUTION_STANDARD.md`
- `AI/CURRENT_CONTEXT.md`

# HIGHEST OWNER-APPROVED ERP ORDER MUTATION CONTRACT GATE V1 (2026-11-04)

**Rule ID: `ERP_ORDER_MUTATION_CONTRACT_GATE_V1` · OWNER-APPROVED · MANDATORY.** Every new/changed ERP order-mutating action (including item editing, status, archive/restore, allocation, stock reservations, shipping, reopen/reship, tracking and order-sync writes) MUST deliver and test **frontend control → exact HTTP method/route → backend controller → server permissions → preflight/business validation → atomic persistence and DB readback/audit** on the **same exact GitHub PR head**. An actionable UI control without a real registered route is an unconditional FAIL; do not silently fall back to a generic permission or SKU error. Positive tests must cover an allowed actor and successful database effect; negative tests must cover unauthorized actor and blocked/invalid state with no partial write. Preserve already approved UI and shipment/accounting boundaries.

The existing Orders/KOL GitHub CI must run Laravel Orders/KOL HTTP tests, a route/UI contract check, order editor Vue tests, TypeScript typecheck and frontend build on that same head. New mutation controls must add focused frontend and backend tests in the same PR. Failed or omitted tests mean `CONTRACT_GATE_FAIL`; no merge/release. Production needs a separately approved Owner `pass`, exact SHA, rollback and post-release route+readback check. Canonical implementation/acceptance checklist: `docs/60_Codex_Operations/runbooks/ERP_ORDER_MUTATION_CONTRACT_GATE_V1_20261104.md`. This is a quality gate, not authorization to change order data or deploy Production.

# HIGHEST US-SM / XLWMS MANUAL OMS DRAFT V1 RULE (2026-10-31)

**OWNER-APPROVED FINAL MANUAL V1 — supersedes all earlier XLWMS one-click web/API/Browser-Agent rules.** US-SM warehouse fulfillment is manual XLSX → OMS operator import/create → operator uploads GENUINE USPS label → operator submits OMS. ERP prepares existing WMS-64 Excel rows (Yangfan, Upload_Shipping_Label, carrier USPS, SKU/address), supports single-order download and approved-pending batch download. Staff MUST inspect the OMS CURRENT draft inbox for the same ERP order before importing; if present, do not import again. If absent, staff may generate a new Excel file with a fresh provider reference regardless of canceled, shipped or processed historical provider orders, without an automatic reship count limit. The manual download itself makes no provider API call and never changes ERP shipment, Tracking or Woo. Keep OMS read-only inventory/status/Tracking and ERP independent manual-ship/AfterShip functionality. **All prior HTTP automatic XLWMS CREATE entrypoints (single, batch, Reship and OMS website web-draft) respond 410; no browser automation or Chrome session credentials.** The signed public OpenAPI CREATE remains blocked. Owner has confirmed real ERP XLSX export and real OMS manual XLSX import PASS on 2026-10-31; do not repeat C41845B or any successful real import. The manual import is the frozen operating route. PR #581 is the current verified Production baseline, while PR #582 has merged to main but was NOT deployed or independently approved for production: no future whole-main release may silently include its export quantity formatting without a new explicit Owner gate. PR #562 M2 OMS-driven ERP shipment auto-apply is superseded and must not be merged; keep existing read-only OMS status/Tracking and staff-controlled ERP manual shipment. Other warehouses unaffected. Production release remains separate Owner pass. Source: docs/60_Codex_Operations/XLWMS_USSM_MANUAL_FINAL_V1_20261031.md.

# HIGHEST OWNER CONTINUOUS AUTHORIZATION / DELIVERY GATE

**Rule ID: `BYL_ERP_CONTINUOUS_OWNER_AUTHORIZATION_V1`. OWNER_APPROVED / ACTIVE / TOP-LEVEL. This gate supersedes all historical wording that requires repeated Owner approval for routine Git delivery or normal in-scope execution.**

Within the same Owner-confirmed Work Package / Roadmap / material scope, the canonical execution loop is:

`IMPLEMENT / FIX / TEST → COMMIT → PUSH → CREATE OR UPDATE PR → WAIT FOR REQUIRED CHECKS → MERGE WHEN GREEN → SYNC LATEST origin/main → CREATE NEXT APPROVED BRANCH / WORKTREE → CONTINUE`

Mandatory rules:

- Once the Owner has confirmed the Work Package, Roadmap item, or equivalent material scope, GPT may execute the full loop above continuously without asking for separate authorization at commit, push, PR creation/update, CI wait, merge, branch creation, ordinary bug remediation, automated testing, or Local/UAT test-environment deployment.
- Required checks and repository protections still apply. If CI/checks fail, diagnose and remediate within the already-approved scope, rerun the checks, and continue. Do not stop merely because a routine check failed.
- Waiting for checks means GPT owns the follow-through: observe the required checks and, once the branch is merge-eligible and all other applicable gates are satisfied, merge without requesting a separate Owner merge approval.
- After merge, refresh from the latest `origin/main` before creating the next sequential Work Package branch/worktree. Do not continue a sequential roadmap package from a stale pre-merge baseline.
- Merging code is not Production release authorization. Production remains a separate hard gate.

GPT must stop and request Owner action/approval only when one of these conditions is reached:

1. **Owner UAT:** any mandatory Owner visual proposal PASS, live Local/UAT page inspection PASS, or other explicit Owner acceptance gate required by the approved workflow.
2. **Irreversible real-data operation:** destructive or materially irreversible migration, deletion, purge, rewrite, or transformation of real/canonical business data.
3. **Production formal release/deployment:** any action that publishes or deploys to the formal Production environment, including a Production release/tag step when it changes live production state.
4. **Owner-only access is required:** login, password, API key, secret, 2FA, account approval, or another credential/action that GPT cannot legitimately supply itself.
5. **Material scope change:** requirements, product behavior, architecture, data model, permissions, business rules, or roadmap scope would materially exceed or contradict the Owner-confirmed Work Package / Roadmap.

Routine implementation decisions that are necessary to realize an already-approved design do not become a new Owner gate merely because they require code changes. Historical documents, Work Packages, comments, or agent instructions that say commit/push/PR/merge requires a separate explicit Owner authorization are subordinate to this rule unless the Owner explicitly revokes or narrows this continuous authorization.

Role authority is governed by the Owner-approved execution-provider routing below:

- GPT Web + Owner: architecture, design, diagnosis, root cause, next-step decisions, and bounded exact remediation/implementation when behavior and scope are already approved.
- US Claude Code: primary implementation provider for large new modules, broad cross-file implementation, complex integrations, materially complex new schema/data-model work, and high-complexity refactors.
- China Codex CLI: test, verification and evidence only on exact GitHub revisions.
- GitHub: unique source of truth and only code synchronization path.

Codex must not modify tracked files, fix failures, commit, push, open implementation PRs, design or diagnose. Claude must not invent architecture, diagnose root cause, widen scope or choose the next Work Package. GPT bounded implementation must not widen approved product scope or bypass Owner UAT, Production release, irreversible real-data, credential, or material-scope gates. Routine Git delivery is governed by `BYL_ERP_CONTINUOUS_OWNER_AUTHORIZATION_V1`.

# HIGHEST EXECUTION PROVIDER / MODEL BUDGET GATE

**OWNER_APPROVED / ACTIVE. This gate supersedes historical wording that required Claude for every tracked-code implementation.**

Default provider selection must minimize unnecessary Claude context/token consumption while preserving correctness and verification:

- Use **GPT Web + US Remote Desktop Commander directly** for bounded, well-understood remediation where architecture/business behavior is already approved or frozen and the change can be verified locally.
- Typical GPT-direct work includes UI/CSS/layout/spacing changes; labels and page-action placement; bounded form/control changes; small bug fixes with an established root cause; exact permission enforcement following an approved policy; test-harness/assertion fixes; TypeScript/typecheck/build fixes; architecture/hash baseline updates for directly changed files; UAT remediation; small route/controller/view corrections; governance/documentation edits; and similarly narrow follow-up changes that do not require new architecture.
- Do **not** start a new Claude session merely for a one/few-file exact remediation when GPT can safely implement and verify it.
- Use **US Codex CLI** for frozen, deterministic low-to-medium complexity implementation where architecture/business behavior is already specified and no new design decision is required.
- Use **US Claude Code** for complex/high-ambiguity implementation, materially interdependent schema/data-model work, complex external integrations, large cross-module refactors, concurrency/state-machine work, or other implementation whose ambiguity materially benefits from Claude.
- When Claude is used, keep the same approved Work Package/session context where practical. Avoid repeated fresh Claude sessions for implementation → remediation → cleanup → hardening when the follow-up is bounded enough for GPT.
- Claude usage requires a concrete complexity reason, not historical habit. If GPT can implement the approved change safely and run the required gates, GPT is the default for the remediation.
- GPT-direct implementation may perform bounded local edits, tests, typecheck, build, runtime/UAT verification, and authorized Git delivery for that Work Package. Commit/push/PR/merge and subsequent in-scope branch creation follow `BYL_ERP_CONTINUOUS_OWNER_AUTHORIZATION_V1`; Production formal release/deployment remains an explicit Owner gate.
- US Codex may be an implementation provider under `AI/EXECUTION_ROLE_MODEL.md` v1.3. China Mac is not part of the default development/verification chain.

Provider choice must never weaken canonical data truth, authorization/security, migrations, accounting, menu governance, UAT evidence, or exact-revision verification requirements.

# HIGHEST IMPLEMENTATION COLLISION / HANDOFF GATE

**OWNER_APPROVED / ACTIVE. Applies globally, including all future Customer work.**

The canonical implementation contract is:

`ONE_WORK_PACKAGE_ONE_BRANCH_ONE_PR + ONE_ACTIVE_IMPLEMENTATION_PROVIDER_PER_WORKTREE`.

Mandatory rules:

- **SAME_FILE_PARALLEL_IMPLEMENTATION = FORBIDDEN.** GPT, US Codex and Claude must never concurrently edit the same tracked file, and must not concurrently implement in the same worktree.
- A worktree has exactly one active implementation provider at a time: GPT+DC, US Codex CLI, or Claude Code.
- Provider handoff is serialized. Before handoff, stop the outgoing provider, capture current branch/HEAD plus `git status`/`git diff`, and make the current working tree the only implementation truth. The incoming provider must read that exact state before editing.
- A stale Claude session must never resume and overwrite later GPT remediation. If Claude returns after GPT has changed the worktree, Claude must refresh/re-read the current diff and approved contract first; historical session state is not code authority.
- A Codex verification-only session verifies the requested exact GitHub SHA/branch and does not repair failures. A US Codex implementation session follows its frozen Work Package and mutates only its dedicated worktree.
- Sequential Work Packages for the same module must start from the latest merged `origin/main` after the prior package is merged, unless an explicitly documented dependency branch is approved. Do not start a later package from an obsolete pre-UAT/pre-merge baseline.
- Owner-UAT-PASS / COMPLETE / FROZEN UI and behavior are regression baselines. Later Work Packages must extend them incrementally. Redesigning, removing, reverting, or replacing frozen behavior requires explicit Owner approval.
- Before a later package reaches Owner UAT, perform a regression diff/audit against the frozen baseline for touched pages/files. Missing approved controls, changed permissions, lost layout behavior, removed translations, or reverted page-action placement are failures, not acceptable reinterpretations.
- Parallel implementation is allowed only in separate worktrees with declared non-overlapping ownership or an approved shared-foundation extraction. If two streams need the same file, serialize them or extract/merge the shared foundation first.
- GitHub remains the final synchronization boundary. Never use agent memory, an old local session, or machine-to-machine copying as authority over the current branch/worktree and GitHub history.

These collision/handoff rules do not alter Owner UAT, Production release authorization, irreversible real-data, credential, security, data-truth, migration, or verification gates. Routine merge authorization is governed by `BYL_ERP_CONTINUOUS_OWNER_AUTHORIZATION_V1`.

Parallel implementation is allowed only under `PARALLEL-WORK-EXEC-001`. Each active implementation stream must obey `ONE_WORK_PACKAGE_ONE_BRANCH_ONE_PR`, `ONE_ACTIVE_AGENT_ONE_WORKTREE`, declared dependencies and shared-foundation extraction rules.

# HIGHEST OWNER VISUAL APPROVAL / UAT GATE

**OWNER_APPROVED / ACTIVE / MANDATORY. Applies to every ERP UI/UX task and supersedes any workflow that would allow implementation before visual approval or closure without Owner inspection of the real Local/UAT page.**

The canonical lifecycle is:

`RENDER / VISUAL PROPOSAL → OWNER PASS → IMPLEMENT → UAT AUTO-OPEN READY → OWNER PASS → CLOSE`

Mandatory rules:

- **PRE-DEVELOPMENT VISUAL GATE:** Before tracked-code implementation begins for any new page, component, layout, interaction, visual redesign, or material UI/UX change, GPT must first present the Owner with a rendered visual proposal/mockup that is sufficiently representative to judge layout, hierarchy, controls, spacing, and interaction intent.
- No implementation provider may begin UI/UX implementation until the Owner explicitly returns `PASS` or an equivalently unambiguous approval for that rendered proposal.
- `OWNER_VISUAL_PASS` is a hard implementation prerequisite. A Work Package must remain `DESIGN_PENDING_OWNER_PASS` while this gate is unresolved.
- **POST-DEVELOPMENT UAT AUTO-OPEN GATE:** After implementation and local verification, GPT must proactively prepare the US development machine for Owner UAT and open every relevant Local/UAT page affected by the Work Package.
- Before asking the Owner to inspect anything, GPT must complete the routine UAT setup itself: start/verify the required local services, use the approved Local/UAT credential, complete login, handle any local browser/domain/SSL/interstitial bypass required for the authorized test environment, navigate to the relevant routes, and leave the pages open in a directly reviewable state.
- For a change spanning multiple pages, views, tabs, or states, GPT must open all materially relevant pages/states needed to judge the implementation rather than presenting only one convenient page.
- The Owner's UAT responsibility is limited to visually/behaviorally checking the already-open real pages and returning `PASS` or feedback. The Owner must not be required to log in, type credentials, perform routine browser bypass steps, navigate to the target pages, or capture/upload screenshots.
- **SCREENSHOT DELIVERY IS NOT A UAT REQUIREMENT.** Files written to `/tmp`, local screenshot artifacts, mockups, automated test output, DOM inspection, or build success are not substitutes for the Owner inspecting the live Local/UAT page. GPT may use screenshots internally for diagnosis, but must not make screenshot delivery the Owner acceptance mechanism unless the Owner explicitly requests screenshots.
- **TEMP ARTIFACT HYGIENE:** Routine Owner UAT must not generate or retain screenshot files merely as evidence. If a temporary screenshot is genuinely needed for diagnosis or the Owner explicitly requests image presentation, store it only in the macOS system temporary area (`$TMPDIR` preferred; `/tmp`/`/private/tmp` are system temp aliases/fallbacks), never in the repository or a persistent user folder.
- **FOREGROUND PRESENTATION:** Never ask the Owner to browse a hidden temp path. When temporary screenshots need to be shown, GPT must bring them to the foreground using the macOS open/Preview/clipboard workflow (including the Owner-requested Command+Option+O-style foreground flow where applicable) or an equivalent direct presentation method. Multiple related images may be opened/presented together. Printing a path such as `/tmp/example.png` is not presentation.
- **MANDATORY CLEANUP:** Temporary UAT/diagnostic screenshots must be deleted automatically as soon as their diagnostic/presentation purpose is complete, and in all cases before the Work Package is closed. Do not accumulate historical UAT PNG/JPG files in `/tmp`, `/private/tmp`, `$TMPDIR`, the repository, Downloads, Desktop, or other persistent folders.
- No UI/UX Work Package may be marked `OWNER_UAT_PASS`, `COMPLETE`, `FROZEN`, `CLOSED`, merge-ready, or otherwise formally收口 until the Owner explicitly returns `PASS` or an equivalently unambiguous approval after inspecting the prepared live Local/UAT pages.
- If the Owner does not PASS, remediate within the approved scope, refresh/reopen the affected real pages in the correct state, and repeat the Owner inspection loop. Do not close based on agent judgment alone.
- **FORBIDDEN:** implement first and seek design approval afterward; treat silence as approval; make `/tmp` screenshots the required acceptance evidence; ask the Owner to perform routine login/bypass/navigation/screenshot work; open only a subset of materially affected pages; bypass either PASS gate because the change appears small or obvious.
- Exception: non-visual backend-only, documentation-only, CI-only, test-only, migration-only, or infrastructure-only tasks do not require a rendered visual proposal or Owner live-page inspection unless they materially change an Owner-visible UI. If such a task changes visible UI behavior, this gate applies to the visible portion.

This gate remains a mandatory Owner UAT stop where applicable, but commit/push/PR/merge after the required Owner PASS follows `BYL_ERP_CONTINUOUS_OWNER_AUTHORIZATION_V1` without an additional delivery-authorization prompt. Production formal release/deployment remains a separate explicit Owner gate, and this rule does not weaken security, canonical data-truth, migration, accounting, menu, or exact-revision verification requirements. Local browser/domain/SSL bypass in this rule means only authorized Local/UAT environment setup; it never authorizes bypassing application permissions, authentication policy, or Production security controls.

# ERP1 GLOBAL VI — OWNER MANDATORY V1

**Rule ID: ERP1_GLOBAL_VI_P0_V1 · OWNER APPROVED · LONG-TERM · MANDATORY.** All new and modified ERP1 backend pages and components, including list, detail, edit, review, dialog, empty and error states, must inherit the same global VI. Canonical standard: \`docs/ui/ERP1_GLOBAL_VI_V1.md\`.

- Use existing \`resources/css/tokens.css\`, \`shell.css\`, shared layouts, controls and GlobalGrid. Do not invent a separate palette, typography, spacing, button, card or table system for an individual module; no unstyled raw HTML business interface.
- Keep all sibling pages of an affected module visually consistent. On legacy changes migrate the touched scope progressively; do not mass-redesign unrelated modules. Respect approved grid, form, compact workspace and page-header contracts.
- Before closure verify every affected real Local/UAT route and relevant interaction state in a browser at desktop and narrow viewport, record route-level evidence, and obtain Owner visual PASS under the existing gate. Functional CI alone is not visual acceptance. Production deployment remains separately authorized.
- ERP1 internal backend only; do not alter ERP2, public customer Share pages, external sites, permission or business/data contracts through this rule.

# OWNER-APPROVED GLOBAL COMPACT WORKSPACE UI GATE V1

**Rule ID: `BYL_COMPACT_WORKSPACE_V1`. OWNER APPROVED 2026-11-11 / LONG-TERM / MANDATORY.** This governs the default visual density and content hierarchy for **every newly created or materially modified BYL ERP page, view, and UI component**. Existing pages are migrated in scoped batches; this rule's activation does **not** claim that existing pages are already migrated or Production-ready.

**Required default:** compress redundant page-header whitespace; preserve essential title, navigation, business tabs and existing **upper-right Page Header Action Zone**; prioritize usable table/form/workspace area; move **noncritical explanations and permanent informational hints** into a small, readable Help Footer **after** the main content. Reuse shared layout components and preserve existing data, status, actions, grid/account preferences, permissions, responsive access and performance. **Blocking errors, failed saves, required validation, permission warnings, destructive confirmations and actionable safety alerts MUST remain visible in context and MUST NOT be buried in the footer.**

**Canonical complete standard:** `docs/ui/BYL_COMPACT_WORKSPACE_V1.md`
**Canonical migration inventory & per-page progress:** `docs/ui/PAGE_MIGRATION_TRACKER_V1.md`
**Cross-project source locator:** `beyourlovercom/erpbeyourlovercom@main:docs/ui/BYL_COMPACT_WORKSPACE_V1.md`

Before any applicable UI change, read the standard, identify/update the scoped tracker item and explicitly check compatibility with the existing **Owner Visual Approval/UAT Gate**, **Form Design Standard**, **Page Header Action Zone**, and **Global Data Grid VI V1.1**. UI work requires Owner-rendered-design PASS before implementation and Owner inspection of the real Local/UAT pages before closure; normal PR/merge and Production release continue to follow their existing distinct authorization gates. UI PRs must provide the standard's checklist, affected routes/views, and evidence of non-regression; absent evidence is **NOT PASS**. Documentation-only adoption does not trigger page UAT or authorize deployment.

The rule is an **Owner-level UI presentation contract**, not permission to override security, accessibility, legal notices, canonical business data, fulfillment, accounting or workflow rules. Do not silently reinterpret conflicting frozen Owner-approved contracts; record the conflict for Owner decision. It becomes mandatory in a different project only after that project's own governance explicitly adopts it.

# HIGHEST UI / FORM DESIGN GATE

For any BYL ERP create/edit/data-entry form task, the highest UI/form authority is:

- `docs/10_Planning_Roadmap/18_BYL_ERP_FORM_DESIGN_STANDARD_V1.md`
- Page-specific form specifications such as `docs/10_Planning_Roadmap/19_PRODUCT_EDIT_V2_UI_SPEC.md`

These rules are OWNER_APPROVED and mandatory unless the Owner explicitly approves an exception. They govern field grouping, VI, spacing, controls, responsive behavior, validation presentation, action hierarchy, and destructive-action placement. Existing developer-style forms must migrate toward this standard when touched.

This UI/form gate does not override repository security, authorization, canonical data-truth, accounting, menu, or execution-governance gates. Where a visual request would violate those higher-order correctness constraints, preserve correctness and stop for Owner/GPT direction.

# MENU BASELINE GATE

Any task that may affect a level-1 or level-2 menu must read:

- `menu/README.md`
- `menu/APPROVED_MENU.json`

before changing navigation, labels, emoji, slugs, URLs, routes, permissions, parent relationships, order, function scope, status, or progress.

If proposed behavior conflicts with the approved baseline and there is no explicit Owner authorization, stop with `MENU_BASELINE_CHANGE_REQUIRES_OWNER_APPROVAL`.

# LOCAL / UAT CREDENTIAL GATE

For every Owner-facing Local/UAT browser test, provision the default temporary credential `admin` / `password` and use it directly to complete the Owner UAT login before handoff. The alias is restricted to `local` or `testing`; never create, enable, seed, or document this credential as a production login.

When a fresh Local/UAT database is created, use `Database\Seeders\LocalUatSeeder` (or an equivalent local-only provisioning step) so the credential exists before UAT. GPT must perform the routine login and authorized Local/UAT browser/domain/SSL bypass itself, then leave all relevant UAT pages open and ready for Owner inspection.

# DEFAULT OWNER UAT VERIFICATION POLICY

Unless the Owner explicitly requests otherwise, US main development machine Local/UAT verification is the default and sufficient acceptance path. China-machine verification is not required after a successful US-machine Owner UAT.

Use China-machine verification only when the Owner explicitly requests it or when a concrete cross-machine/region-specific issue cannot be verified on the US machine alone.

# HIGHEST PAGE-LEVEL ACTION PLACEMENT GATE

**Implementation baseline: OWNER_UAT PASS / COMPLETE / FROZEN / CLOSED (Batch 1 + Batch 2). The rule remains active and mandatory for future work.**

For every BYL ERP page, all page-level actions must be consolidated into one canonical Page Header Action Zone at the upper-right of the page header. This applies to Create, Edit, Show/Detail, Index/List, dashboards, import/export workflows, and other operational pages.

Page-level actions include Save/Create/Update, Cancel, Back/Back to List, Edit, New/Create, Import, Export, Archive/Restore, Delete, and any other action whose scope is the current page, current primary record, or current workflow. Do not duplicate or scatter those actions at the page bottom, beside unrelated cards, or across multiple page regions.

Within the upper-right cluster, navigation/cancel actions come first, secondary business actions next, destructive actions remain visually separated and confirmation-protected, and the single dominant primary action is rightmost. On narrow screens the same header action zone may wrap, but it must remain at the top and must not migrate to a bottom action bar.

This rule does not move table-row actions, field-local actions, filters/search controls, pagination, or modal-local actions out of their own context. Existing pages are migration candidates; whenever an existing page is materially touched, its page-level actions must be brought into compliance.

This is an OWNER-APPROVED HIGHEST UI interaction rule and applies globally unless the Owner explicitly revokes or replaces it.

# GLOBAL DATA GRID VI V1.1 GATE

**Rule ID: `BYL_GLOBAL_DATA_GRID_VI_V1_1`. Implementation baseline: OWNER_UAT PASS / COMPLETE / FROZEN / CLOSED. The rule remains active for BYL ERP and is portable to other projects when explicitly invoked.**

For every primary business list or data-workbench page, default to the Global Data Grid VI pattern unless a documented exception applies. Simple embedded tables with only a few stable columns may remain Simple Tables.

The canonical layout is: identity column fixed at the left, configurable data columns in the middle, and row actions fixed at the right. The compact table-header far-right `…` is the canonical Column Settings trigger. Column Settings supports show/hide, drag reorder and restore defaults without permanently consuming vertical space. Wide grids may scroll horizontally.

Every displayed field must come from an explicit canonical authority or an explicit relation/aggregate/virtual projection. Never copy Order, Shipment, Inventory, Finance, Customer or other business truth into another resource merely to make a grid easier to render, and never fabricate unavailable fields for presentation.

Primary grids that can grow materially must use server-side pagination/filtering/sorting. Sort/filter keys are allowlisted logical keys; arbitrary database-field passthrough is forbidden. N+1 row loading is forbidden.

Personal grid layout is a user-account preference, not a device preference. In BYL ERP, canonical persistence is the single generic `user_ui_preferences` authority keyed by `(user_id, namespace)` with versioned namespaces such as `grid.{resource}.{view}.v{version}`. Browser storage is cache/migration fallback only and must never become canonical authority. Do not create per-module Grid preference tables or a database-backed column registry.

Stored preferences may contain UI choices only. Current code/config remains authoritative for allowed columns, labels, source mappings, formatting and permissions. A Preference Sanitizer must remove unknown/duplicate/disallowed keys, restore required/default columns, and must never allow a saved preference to bypass current permissions.

The complete canonical contract is `docs/10_Planning_Roadmap/26_BYL_ERP_GLOBAL_DATA_GRID_VI_V1_1.md`.
Cross-project canonical source locator: `beyourlovercom/erpbeyourlovercom@main:docs/10_Planning_Roadmap/26_BYL_ERP_GLOBAL_DATA_GRID_VI_V1_1.md`.

## Cross-project invocation

`BYL_GLOBAL_DATA_GRID_VI_V1_1` is a portable, framework-agnostic UI/data contract. Any other project may adopt it by explicitly referencing this Rule ID in that project's `AGENTS.md`, work package, architecture document, or Owner instruction. Once invoked, preserve the Visual, Column, Query and Preference contracts while adapting implementation details to that project's framework, database and authentication model.

Do not assume Vue, Laravel, `useAccountGridPreferences`, or the literal `user_ui_preferences` table name outside BYL ERP. A different project may implement equivalent adapters and persistence, but it must preserve one generic account-preference authority rather than per-module preference stores. If a target project has no authenticated user/account concept, it cannot claim full V1.1 account-sync compliance unless the Owner explicitly defines an equivalent identity authority.

When a target project's explicit Owner-approved local rule conflicts with this portable contract, do not silently override either rule; stop and surface the conflict for Owner resolution.


# PERMANENT DATA LIFECYCLE GOVERNANCE V1

**Rule ID: BYL_ERP_DATA_LIFECYCLE_V1. Owner authorized R2–R7, 2026-12-04. Applies to every future ERP development branch.**

- Classify persisted data: L1 core business, L2 business/security evidence, L3 operational telemetry, L4 unused temporary/preview artifacts, L5 verified cold archive. L1/L2 and unresolved exceptions must not be deleted on age alone.
- High-frequency polling, sync, retry and scheduler writers must use stable business identity, semantic change detection, bounded retries or compact repeat summaries. No unchanged full snapshots or indefinite repeated healthy event inserts. Preserve current freshness, first/last and true state changes, and independent fulfillment proof. Do not reduce synchronization frequency or bypass provider/financial safety.
- Every new or changed database migration must declare its lifecycle contract in docs/data-lifecycle-migrations.json in the same PR (classification, growth bound, retention, recovery). Existing legacy migrations remain grandfathered until touched. New high-frequency writers require an idempotency/repeated-input regression test. The lifecycle CI checks migration declarations and the core regression suite; review must additionally inspect writer semantics.
- Do not use generic DELETE-by-age, TRUNCATE, disabled FK checks, or unverified production purge. Only explicit approved policies may remove online copies after private encrypted dual-copy verification, exact preview and source lock, original-row recovery evidence and atomic catalog registration. Employee/manual/security/financial records, order history, active exceptions and fulfillment evidence are not expendable. Automatic Woo inbound snapshots may be moved offline under the approved scope while remaining queryable by order.
- Production apply is OFF by default; source changes/UI releases and historical cleanup require controlled authorization, verified backups, separate mirror filesystem and a recovery rehearsal. Do not imply space is physically reclaimed until measured; table rebuilds require separate maintenance approval.
- The admin Database Health surface is read-only. Report actual measured capacity, actual maintenance state and missing prerequisites; never fabricate savings or enable destructive action through the UI.
- Canonical implementation and operating runbook: docs/10_Planning_Roadmap/ERP1_DATA_LIFECYCLE_V1_20261204.md.


## ERP1 API protection permanent governance (2026-12-10)
All application API credentials default locked; exact Owner identity, current login password, independent password, and explicit per-API single-use authorization are mandatory for changes. Chat approval is not an unlock. Deployment, automation, CLI and ordinary administrators must never rotate API credentials. Keep encrypted vault and identity pin destination-local, outside release and backup; restore must preserve destination credential identities and must not activate source credentials. Authentication protection must preserve business intents and must not trigger automatic credential change. See docs/10_Planning_Roadmap/ERP1_API_MANAGEMENT_PROTECTION_V1_20261210.md for release gates and scope limits. Do not claim production acceptance without evidence.

## Global Grid Preference Persistence V2.0 — mandatory compatibility contract

- Applies to all ERP GlobalGrid/OmsGrid account-scoped lists, not to one role or product field.
- Adding any optional field to an existing or new list MUST default to unchecked (hide/initialHide true), including first-login and explicit default-reset paths. Do not silently add mandatory fields; any new mandatory system column requires explicit Owner approval.
- Keep existing column IDs stable. Never rename/remove/reuse a saved ID or change a column's default pin/visibility as a side effect of a release. If a replacement is unavoidable, document an explicit lossless alias and test all saved layouts first.
- Store ordered left/right field IDs, not just counts. Programmatic schema updates, permission changes, viewport resize, cache refresh, and normal data refresh must not overwrite those IDs. A temporarily unavailable ID is a reservation, not permission to move another field into its slot.
- The server account record is authoritative. Use revision-checked writes; retain unconfirmed human edits locally, retry on recoverable failure, and show a conflict rather than silently overwrite another device's changes. Do not persist program-generated default layouts as human edits.
- General reset must preserve fixed IDs; pin changes must come from explicit user action. Before any release touching a Grid definition or layout schema, run preservation regressions with existing preferences, old/new column IDs, cross-account isolation and narrow viewport. No production settings may be cleared or bulk reset.

## ERP Blog Publishing V1.1 — U8 content and record governance (2026-12-15)

- Native Google Docs publishing uses Gutenberg paragraph, heading, image, list/list-item and standalone shortcode blocks; do not globally disable HTML escaping. Normalize only the bounded standalone product_card ID grammar, verify each original ID against the authenticated target WooCommerce product read API before any taxonomy, media or post mutation, and fail closed for unsupported content or unavailable/unpublished IDs. No automatic product substitution or source SEO rewriting.
- Keep the existing publication ledger, permissions, native idempotency receipts, explicit duplicate review and cancellation semantics. Reuse GlobalGrid with account-scoped persistent preferences, full server-side search, bounded pagination and status filters; keep action/review dialogs on the existing page. Do not create per-article ERP pages or another ledger.
- Do not silently rewrite an existing WordPress article. A repair of an already scheduled article must preserve its identity, content intent, author, taxonomy, SEO, media and original schedule and use an approved editorial operation with readback. A verified conversion candidate is not evidence that the actual editor or production post has been repaired.
