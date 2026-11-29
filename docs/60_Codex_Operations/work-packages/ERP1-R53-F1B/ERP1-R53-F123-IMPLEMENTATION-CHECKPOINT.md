# R5.3 F1–F3 implementation checkpoint

ERP1 only, existing PR #918. Owner explicitly authorized F1–F3; this is a gated implementation checkpoint, not completed exhaustive registry or a release candidate. Main 8c906a248205ff01ba9914dd772c9f94bd4a1277 merged at 66fe292f8da6140c68d5c6ca94bcb61e71f13281; preserved compact master toolbar and both scrollbar/SKU browser tests. Worktree US Mac mini via self-hosted DC. No production database or external warehouse operation, no 007windows switch, no ERP2.

## F1 inventory

Prior 2,552 physical fields retained, 951 have Chinese names and candidate source/relationship. All 736 direct fields are labelled; 700 scalar/list candidates, 29 structured pending, 4 diagnostic review, 3 security review. Source ledger 2,950 file/key pairs; 60 derived candidates. Added 77 explicit structured candidate paths for allocation/manual assignments, financial missing facts, and shipment packaging/billing history. They are not executable access grants. Main PR #943 changed SKU presentation but not migrations; raw, final and display identities remain separate. Actual MySQL metadata, remaining 1,601 unlabelled physical fields, full dynamic key expansion and role-by-field parity still open.

## F2 pilot

OrderFieldRegistry uses 96 explicit core physical field definitions, a local/testing-only switch (default OFF), existing page-authorized Order collections, whitelist intersection, parent/trash/KOL scope checks, separate analysis.view gate, selected canonical IDs or account preferences, bounded batch relation loading. No arbitrary ID endpoint or raw model/payload exposure. The pilot gates for address email/company and item price are conservative temporary choices, not final permission policy; existing page props are unchanged. Do not treat all 96 as available to each actor. Structured and derived fields not yet runtime mapped. Multi-item values preserve item IDs and null, displayed in order. Full production permission parity and performance gates open.

## F3 pilot adapters

Same GlobalGrid registry projection used by order master, domestic and overseas shared workbenches, customer/collaboration modern grid, logistics awaiting/transit/exceptions, review, Tingon and trash. Explicit order_id lookup when the underlying row is a shipment. Existing page column aliases/renderers/default layouts retained; added canonical fields initially hidden, not compulsory. User can remove business data columns. New selected fields fetched via Inertia partial reload, account preference persistence. Use initialHide to avoid re-hiding selected columns on reactive refresh. Original page filters, query scopes and actions unchanged. Additional entry points (KOL/OMS, allocation, archive, native completed/cancelled, warehouse shipment projection, finance, etc.) still need migration. Existing aliases require deduplication and exact visibility/action-link parity. New fields not yet server-sort/filter enabled. Complete selected-field loader and permission tests before any release.

## Evidence

- TypeScript passed after expanded adapters; Vite build and 30-tab guard passed in final browser run.
- Frontend targeted expanded regression: 465/465 (37 files).
- Backend expanded regression: 206/206 (4,077 assertions); subsequent additional pilot-specific test suite 5/5 (147 assertions). Counts overlap, not additive.
- Isolated Chrome final 3/3: selected phone value, hiding ERP number and retained view action after refresh; prior horizontal scrollbar regression; latest SKU display. Isolated cleanup PASS.
- New runtime tests cover catalog identity on master/domestic/oversea, selected-only values, unauthorized finance/password rejection, order scope, account preference isolation, multi-line quantities, customer/transit/trash scope. Other expanded pages only code/general regression verified, not full active-pilot UI UAT.

Next: complete F1-B and audited registry expansion; migrate remaining entry points, resolve aliases/role parity, server-side filters/sort, field coverage diff and 007windows actual UAT. No Production authorization or deployment.
