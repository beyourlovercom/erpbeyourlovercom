# Tracking Center V1.0 (#1111) — implementation and UAT evidence

## Scope and gate

Owner approved the number-click-to-copy plus single external-link design. V2 #1117 remains PAUSED. No tracking API, polling, credentials, order/shipment mutation or new menu. Reuse OmsGrid, clipboard/global feedback, carrier master and Guides. Existing shipment and registry field authority stays canonical. 4PX return-file 原单号 is the matching order reference, 转单号 is the persisted tracking number; do not invent another physical tracking number. A/B/C detail uses each actual shipment's carrier; aggregated values with ambiguous pairing use labeled generic lookup. Original/transfer historical data not separately persisted is not fabricated. Existing editing controls remain independent.

## Local verification (US Mac, 2026-12-10)

- Isolated worktree from main cf89f178; dedicated SQLite DB and synthetic UAT records only. Both additive migrations and LocalUatSeeder succeeded. Guide published in local test DB.
- Focused Vitest 13 files / 318 tests PASS before final punctuation alignment; final focused link/component 10 tests PASS. PHP CarrierMaster/OrderMaster/Guides and validation 40 tests / 882 assertions PASS. TypeScript PASS before final small punctuation/style change. Build PASS before final small change; rerun exact head.
- Actual headless Chromium login: synthetic detail IDs 3 USPS and 4 4PX: click copies exact full tracking; separate popup matches expected domain and exact number; original page preserved. External URLs intercepted for synthetic data, so this is not proof of actual carrier response. Guide page and embedded diagram render; narrow 390px detail renders query action. Master grid rendered, but the optional tracking column was not visible in first browser check; follow-up column-settings browser automation was blocked by the tool safety check. Do not mark master UAT PASS or circumvent. Source/test coverage is not a substitute.
- Existing order registry selection/pagination/permissions retained. No full Tencent document available: guide uses known screenshot scope and verified existing implementation, schematic diagram clearly labeled.
- Actual external USPS and 4PX pages with real shipment references and complete Owner Local visual approval remain pending, as do exact HEAD CI, merge, production backup/migration/release and authenticated readback. No production business data or configuration changed.

## UAT routes
Local only: /orders, /orders/3, /orders/4, /guides/tracking-center-v1; also verify /customers/orders, /sync/orders, domestic/overseas and carrier editor. No real order submission or sync action. Record result per view before marking release complete.
