# Canada Restock V2.7 — One-Click Document Download

Owner requirement: ordinary document downloads are direct actions, not an inbound submission or a second approval. Show warnings without blocking unrelated files.

- Reuse existing verified binding or exact reference lookup. Historical order 007-BH-20261208-BF9049D4EB uses the independently verified document-only CA202612 / IC996322612080001 mapping, scoped to the immutable final snapshot hash. Do not infer identity from counts or SKU similarity. Other historical references without an exact match use the separate exception path; no automatic inbound binding.
- Ordinary buttons call one-click endpoints without entering an RO, preview token or acknowledgement. Existing exceptional manual lookup and inbound creation workflows remain separate.
- Reuse existing official PDF verification, SKU catalog, blue-label job and final PI/PL exporter. Partial ZIP includes available documents, manifest, Chinese explanation and hashes; partial filename never claims all files are present.
- Preserve RBAC, actual provider identity, label print approval, no inventory mutation or automatic external create. No database migration or production credential changes.
- Read-only real order 4: official PDF 43,834 bytes / SHA256 dcc42f0151e913e4b8f9085cfc876ac320378ec4f38866f2ae35b001f3bd37c8; cartons 4 and 6 warnings only. Real partial package includes PI-PL.xlsx, official carton PDF, manifest and explanation. Catalog 16/17 verified; print approval false. The remaining labels are not represented as available.
- Local tests and synthetic isolated browser independently verified the direct HTTP/download paths. CI and production release remain separate gates.
