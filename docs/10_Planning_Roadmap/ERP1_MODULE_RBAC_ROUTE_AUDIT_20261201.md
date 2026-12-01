# ERP1 R2 route inventory — base 8e7bbcd0 + R1

Generated from isolated Laravel route:list --json. 606 registered routes (includes system, compatibility and ERP2 verification-only routes; no ERP2 source edits).

| Route prefix | Count |
| --- | ---: |
|  | 1 |
| _erp2 | 1 |
| _uat | 1 |
| account | 4 |
| accounting | 13 |
| api | 6 |
| architecture | 1 |
| customers | 43 |
| dashboard | 1 |
| guides | 11 |
| inventory | 63 |
| kol | 100 |
| login | 2 |
| logistics | 136 |
| logout | 1 |
| marketing | 11 |
| notifications | 6 |
| orders | 35 |
| procurement | 1 |
| procurement-orders | 2 |
| products | 75 |
| purchase | 10 |
| search | 1 |
| setting | 1 |
| settings | 32 |
| storage | 2 |
| sync | 36 |
| system | 2 |
| ui | 2 |
| up | 1 |
| user | 5 |

## Existing system.permissions.manage route gates

- GET|HEAD /customers/import — customers.import
- POST /customers/import/preview — customers.import.preview
- GET|HEAD /customers/import/template — customers.import.template
- POST /customers/import/{batch}/confirm — customers.import.confirm
- GET|HEAD /customers/library/export — customers.library.export
- POST /customers/library/import — customers.library.import
- GET|HEAD /customers/orders/export — orders.export
- GET|HEAD /kol/affiliatewp/binding-activation — kol.affiliatewp.binding-activation
- POST /kol/affiliatewp/binding-activation/prepare — kol.affiliatewp.binding-activation.prepare
- POST /kol/affiliatewp/binding-activation/{bindingBatch}/apply — kol.affiliatewp.binding-activation.apply
- GET|HEAD /kol/affiliatewp/tencent-import — kol.affiliatewp.tencent-import
- POST /kol/affiliatewp/tencent-import/preview — kol.affiliatewp.tencent-import.preview
- GET|HEAD /kol/email-center — kol.email-center
- PATCH /kol/email-center/settings — kol.email-center.settings
- POST /kol/email-center/tasks/{task}/cancel — kol.email-center.cancel
- GET|HEAD /kol/import-activation — kol.import-activation
- POST /kol/import-activation/prepare — kol.import-activation.prepare
- POST /kol/import-activation/{activationBatch}/apply — kol.import-activation.apply
- POST /logistics/rates/draft — logistics.rates.draft
- POST /logistics/rates/preview — logistics.rates.preview
- POST /logistics/rates/{version}/approve-germany-domestic — logistics.rates.approve-germany-domestic
- GET|HEAD /marketing/emails — marketing.emails
- PATCH /marketing/emails/affiliate/settings — marketing.emails.affiliate.settings
- POST /marketing/emails/affiliate/tasks/{task}/cancel — marketing.emails.affiliate.cancel
- POST /marketing/emails/woo — marketing.emails.woo
- POST /orders/archive/{order}/restore — orders.archive.restore
- POST /orders/collaboration/partners — orders.collaboration.partners.store
- PATCH /orders/collaboration/partners/{partner} — orders.collaboration.partners.update
- GET|HEAD /orders/trash — orders.trash.index
- DELETE /orders/trash/{order} — orders.trash.purge
- POST /orders/trash/{order}/restore — orders.trash.restore
- GET|HEAD /settings — shell.settings
- GET|HEAD /settings/emails — settings.emails
- PATCH /settings/emails/affiliate/settings — settings.emails.affiliate.settings
- POST /settings/emails/affiliate/tasks/{task}/cancel — settings.emails.affiliate.cancel
- POST /settings/emails/woo — settings.emails.woo
- GET|HEAD /settings/fx — settings.fx
- PUT /settings/fx — settings.fx.update
- PUT /settings/order-identity — settings.order-identity.update
- GET|HEAD /settings/roles-permissions — settings.roles-permissions
- PUT /settings/roles-permissions/{preset} — settings.roles-permissions.update
- GET|HEAD /settings/statuses — settings.statuses
- PUT /settings/statuses — settings.statuses.update
- GET|HEAD /settings/users — user.index
- POST /settings/users — user.store
- GET|HEAD /settings/users/create — user.create
- PUT|PATCH /settings/users/{user} — user.update
- DELETE /settings/users/{user} — user.destroy
- POST /settings/users/{user}/disable — user.disable
- GET|HEAD /settings/users/{user}/edit — user.edit
- POST /settings/users/{user}/enable — user.enable
- POST /settings/users/{user}/password — user.password
- POST /settings/users/{user}/permissions — user.permissions
- POST /settings/users/{user}/role — user.role
- GET|HEAD /sync/customers/import — sync.customers.import
- GET|HEAD /system/runtime/health — system.runtime.health
- GET|HEAD /user — unnamed
- GET|HEAD /user/create — unnamed
- GET|HEAD /user/{user}/edit — unnamed

## Policy decisions

- Orders operational archive restore: explicit orders.restore, legacy administrator access preserved. Trash/purge remain system-only. Customer legacy email export and customer bulk PII import/export retain original security boundary; normal OMS and generic order export retain their current scoped access. Partner identity/prefix management remains admin-only because it affects canonical order identities.
- Logistics draft preview/upload: logistics.rates.import, preserve administrator access. Rate approval stays system-only. Historical import/real provider dispatch gates unchanged.
- Marketing email center: read-only Woo inventory access by module; external email configuration and affiliate tasks remain independently administrator protected.
- KOL binding/import activation, global system, backup, external writes, payout approval/execute remain separately protected.
- All ordinary product, inventory, logistics, order and marketing routes using existing registered keys inherit via the central module catalog. Additional specialized gates must be reviewed; do not replace system permission globally.

- KOL team/owner scope, approval and AffiliateWP management remain distinct explicit rights (kol.views.manage, kol.approvals.manage, kol.affiliates.manage); ordinary KOL module access does not promote a specialist into a manager.
