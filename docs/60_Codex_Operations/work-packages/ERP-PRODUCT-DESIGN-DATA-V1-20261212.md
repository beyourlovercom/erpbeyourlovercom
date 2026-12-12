# ERP Product Design Data V1.0 — R0 source audit / implementation contract
Date: 2026-12-12. Owner accepted the interactive HTML proposal. ERP1 only.
Baseline main: 78d30961022b5b0d2f12322f1d28b15abe437f8d. Separate release approval required by AGENTS.md.
## R0 verified source
- Existing entry: Products/WeightEvidence.vue, ProductWeightEvidenceController, /products/weight-evidence. Add only a designer tab; reuse existing GlobalGridTemplates/DataGrid controls and SKU selector.
- Existing product identity: products.id, SKU/name/barcode_69, weight_kg/shipping_weight_kg and length_cm/width_cm/height_cm. No duplicate product table or inferred SKU aliases.
- Existing register: product_parameter_submissions (migration 2026_10_14_010000, task_id made nullable by 2026_10_15_010000). JSON measurements/accessories, status varchar(16), actor and timestamps, index(product_id,status). Reuse; no new schema expected.
- ProductInlineParameterController already separates canonical master updates from submitted measurements. ProductController::show consumes approved measurements and sharedPackagingMeasurements.
- ProductRestockParameters already resolves approved, restock_ref, restock_actual and packaging standards per product IDs. Extend as a labelled lowest-priority design reference only; keep authoritative consumers unchanged until tested.
- PackingListRows reads immutable physical carton snapshots. Do not edit historical cartons or substitute design estimates for actual weights.
- ProductPackagingProfile handles actual packaging presets/media, not engineering design metadata. Keep it intact.
- AuthorizationKeys, PermissionCatalog, ModulePermissionCatalog and shell navigation are existing canonical permission mechanisms. products.parameters.submit is factory assignment, not designer rights.
## R1–R5 binding contract
- Use dedicated design_draft/design_ref statuses in existing register; validate status isolation in factory history, ProductController and logistics projections. Draft not visible to planning. Save only changed snapshots; published design revisions immutable, with optimistic revision check under product lock and existing AuditRecorder. No new approval layer.
- Existing canonical field names for overlapping measurements: package_length_cm, package_width_cm, package_height_cm, color_box_gross_kg, net_weight_kg, units_per_carton, carton_length_cm, carton_width_cm, carton_height_cm, carton_gross_weight_kg. Design-only keys for layout axes, flat-card mm dimensions, material, top/bottom layers, estimated contents and carton/tare kg, explicit N/A flags, proposed product dimensions/barcode when canonical is absent or conflicting. Never silently update a canonical barcode, weight or master dimension from design estimates. Prefer read-only existing barcode; propose conflicting/new values separately.
- UI uses mm, existing physical length keys use cm; convert exactly once at boundary. kg stored as kg. Barcode is a string, retain leading zeros and existing 8–14 digit validation. Product identity exact product_id. Unknown != zero != N/A.
- Quantity is integer product of layout axes; estimated gross = contents + carton/auxiliary; CBM derived from dimensions (cm^3 / 1e6). Compare theoretical envelope to outer dimensions as warning only, not proof of fit. Prevent mixing carton size/weight from a design with another pack count. No fabricated actual weights.
- SF036C fixture: 338x195x122 mm; layout 1x2x3; 6 PCS; outer 351x404x397 mm; flat card 336x389 mm; B3B; top/bottom 1 each; contents 12 kg + carton 2 kg = 14 kg estimate; CBM 0.056296188. Barcode unknown, no invented value. Example actual carton 404x315x397 mm / 11.7 kg remains distinct.
- New designer-specific permission via canonical catalog, minimal route payload (id/SKU/name, relevant parameters only); no products.operate grant, no factory review, cost, order/customer access. Same URL/tab entry, preserve universal dashboard default and authorized workspace resume; add scoped shortcut rather than changing global login behavior.
- Product360 read-only source-labelled design view and existing edit entry may reuse the same design editor for authorized staff; no duplicate records. Existing factory approval and weight adoption unchanged. Restock planning may explicitly use design reference where missing; actual packing/export requires actual data per current contract.
- Grid: one row per eligible product/SKU, scoped search/page, completeness derived once, Excel paste validation, dirty-row save and publish, clear errors per SKU, details drawer, existing column settings/density/maximize. No per-row DB query or polling. Optional fields not applicable explicitly.
## Acceptance / release gates
1. R1: validated data model, draft vs published, stale edit, idempotency, exact SKU, no factory queue contamination; unit tests.
2. R2–R3: actual Vue tab using shared components, bulk paste, validation, draft, publish, completion counts and browser checks.
3. R4: Product360 source display and planning fallback without writing formal parameters or altering old snapshots; tests for different carton counts and SF036C conflict.
4. R5: role/effective permission tests, direct URL denial for unauthorized operations, minimal payload; preserve existing dashboard access.
5. R6: isolated ERP testing on 007Windows, full affected CI, PR; separate release approval, applicable backup, deployment/readback and canonical changelog. Do not mark released until observed.
## Status
R0 source audit completed against baseline; physical production schema, implementation, CI, UAT and release not yet verified. No production writes. This is a work package, not feature completion.

## Owner-approved R1–R5 execution binding (2026-12-12)
EXECUTION_PROVIDER: US_CODEX_CLI
ONE_ACTIVE_IMPLEMENTATION_PROVIDER_PER_WORKTREE: true
Implement R1–R5 within this worktree only, using the contract above; tests with isolated SQLite memory and frontend unit tests only; no shared runtime, production DB, actual orders, deployment, merge or other worktrees. Routine branch commit/push and one draft delivery PR authorized after verification; report exact tests, failures, and unmet requirements. R6 browser/007Windows UAT and production release remain separate. No migration unless explicitly approved; use the existing indexed register. If an ambiguity blocks an individual item, record it and complete independently safe items. Preserve draft vs published, product lock/revision, permission boundary and actual-carton snapshots. Do not copy production configuration or credentials. GPT direct R0 completed and handed over clean branch; no concurrent provider writes.

## Serialized implementation handoff
US Codex session exited after verified calculation core (3 tests, 10 assertions); Git metadata was outside its sandbox. GPT+DC takes over the bounded backend core with no concurrent writer. Publishing requires packaging/carton dimensions, layout and estimated weight inputs; optional barcode remains unknown when absent, and explicit N/A applies to flat card, color box and product dimensions. No formal values are auto-overwritten.
