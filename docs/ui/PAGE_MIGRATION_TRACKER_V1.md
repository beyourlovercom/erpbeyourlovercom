# BYL ERP 页面 Compact Workspace 改造总表 V1.0

> 规则：[BYL_COMPACT_WORKSPACE_V1](./BYL_COMPACT_WORKSPACE_V1.md) · **唯一范围：ERP UI 布局迁移；不修改业务逻辑**
> 起始日期：2026-11-11 · 来源：menu/APPROVED_MENU.json v2.1（只证明批准的导航入口，不证明页面已运行或已改造）
> **规范已批准 ≠ 页面改造 ≠ Dev 通过 ≠ 合并 ≠ 正式发布。** 本表独立维护各门禁。

## 0. 执行原则与总体进度

- 批准的 ERP 菜单包含 **13 个一级模块、66 个二级入口**；本表以 **66 个二级入口 + 仪表盘首页 1 个条目**建立 **67 项导航入口清单**，部分入口复用组件/URL。页面详情、编辑、弹窗或隐藏工作区必须在基线审计时补录，67 并不是已核实的实际独立页面数量。
- **首批 P0 国内发货 9 个业务视图**，基于一套共享布局逐项验收，不允许复制 9 份 CSS。
- 截至 2026-11-11：**P0 国内发货九视图已完成共享布局实施、Owner 视觉 PASS、PR #712 合并和正式发布；登录后 Production 九视图视觉复核仍待记录**。其他模块另按其自身里程碑推进。
- 每次完成一个真实门禁，填写 Evidence、PR/Exact SHA、实际 Owner PASS 和生产读回；不得仅凭文档宣布页面已上线。

### 分期

| 阶段 | 工作范围 | 初始状态 |
| --- | --- | --- |
| P0 | 国内发货共享布局 + 9 视图 | **已部署 Production；生产登录后视觉复核待补** |
| P1 | 其他物流 6 入口 | 待基线盘点 |
| P2 | 同步 5 + 订单 4 入口 | 待基线盘点 |
| P3 | 客户 5 + 库存 5 + 产品 4 入口 | 待基线盘点 |
| P4 | 营销、网红、采购、会计、指南、设置、仪表盘 | 待基线盘点 |
| X | 非菜单页/弹窗 + 其他项目的独立引用 | 待逐项目审批 |

## 1. P0：国内发货九个业务视图

共同入口：**/logistics/china**。视图名称来自 Owner 确认的真实业务清单；具体 URL 中的 view 参数须实施前审计实际路由，不得猜测。

| 视图 | 视觉方案 | 共享布局代码 | Dev 验证 | Owner 真实 UAT | Git 合并 | Production |
| --- | --- | --- | --- | --- | --- | --- |

| 待审核 | 已批准（共用模板） | 已合并 #712 | 前端 54/54 PASS；浏览器结构 9/9 PASS | **Owner PASS 2026-11-11** | **已合并 281b429** | **已部署；公共健康检查 PASS；登录后视觉待复核** |
| 缺货单 | 已批准（共用模板） | 已合并 #712 | 前端 54/54 PASS；浏览器结构 9/9 PASS | **Owner PASS 2026-11-11** | **已合并 281b429** | **已部署；公共健康检查 PASS；登录后视觉待复核** |
| 待发货 | 已批准（共用模板） | 已合并 #712 | 前端 54/54 PASS；浏览器结构 9/9 PASS | **Owner PASS 2026-11-11** | **已合并 281b429** | **已部署；公共健康检查 PASS；登录后视觉待复核** |
| 今日订单 | 已批准（共用模板） | 已合并 #712 | 前端 54/54 PASS；浏览器结构 9/9 PASS | **Owner PASS 2026-11-11** | **已合并 281b429** | **已部署；公共健康检查 PASS；登录后视觉待复核** |
| 今日速达 | 已批准（共用模板） | 已合并 #712 | 前端 54/54 PASS；浏览器结构 9/9 PASS | **Owner PASS 2026-11-11** | **已合并 281b429** | **已部署；公共健康检查 PASS；登录后视觉待复核** |
| 今日纬狮 | 已批准（共用模板） | 已合并 #712 | 前端 54/54 PASS；浏览器结构 9/9 PASS | **Owner PASS 2026-11-11** | **已合并 281b429** | **已部署；公共健康检查 PASS；登录后视觉待复核** |
| 异常订单 | 已批准（共用模板） | 已合并 #712 | 前端 54/54 PASS；浏览器结构 9/9 PASS | **Owner PASS 2026-11-11** | **已合并 281b429** | **已部署；公共健康检查 PASS；登录后视觉待复核** |
| 速达订单 | 已批准（共用模板） | 已合并 #712 | 前端 54/54 PASS；浏览器结构 9/9 PASS | **Owner PASS 2026-11-11** | **已合并 281b429** | **已部署；公共健康检查 PASS；登录后视觉待复核** |
| 纬狮订单 | 已批准（共用模板） | 已合并 #712 | 前端 54/54 PASS；浏览器结构 9/9 PASS | **Owner PASS 2026-11-11** | **已合并 281b429** | **已部署；公共健康检查 PASS；登录后视觉待复核** |

**2026-11-16 国内历史订单导航变更（新 Work Package；不抹除上表历史验收）：**
Owner 已对统一列表 + 第二行筛选的交互预览明确 PASS。`速达订单` 与 `纬狮订单` 两个累计历史 Tab 在新版本退出导航，统一替换为 `全部国内订单`（`view=all`），保留 `今日速达`、`今日纬狮`。旧累计书签 `view=4px` / `view=weship` 转向 `view=all&filter_carrier=4px|weship`；原 Shipment、Tracking、模板下载/回传与业务状态不迁移、不删除。筛选在服务器查询级执行，保留分页与 Global Grid 账户偏好。当前此项：**DESIGN_PASS；开发/自动测试进行中；真实 Local/UAT Owner PASS、合并、生产读回分别待核验**。此变更覆盖旧 R4-7A/B 的双累计历史入口设计，不改变其历史实施证据。

**2026-11-19 产品液体/物料全称独立 Work Package（不改变旧 P0 视觉验收）：**
`ERP-PRODUCT-LIQUID-MATERIAL-20261119` 在隔离分支开发 Product360 物料全称/带液体字段、国内待发货固定含液体标识、产品/订单/库存/海外/外采表格可选物料全称。仍复用现有 Compact Workspace 和账户级列偏好；Owner 已在美国 Mac mini 本地隔离 UAT 实页检查后于 2026-11-19 回复 PASS；PR #806 自动测试 11/11 PASS（该版本前一提交），等待最终文档提交后 CI 和合并，尚未发布 Production。具体证据和门禁见 `docs/60_Codex_Operations/ERP_PRODUCT_LIQUID_MATERIAL_V1_20261119.md`。

**Global Grid 独立发布门禁（与九视图 Compact Workspace 视觉门禁分开）：**
2026-11-11 R4-6「异常订单」PR #723 已合并并受控发布，
Owner 正式站六项视觉验收 PASS，Global Grid 7/9 个视图完成。
R4-7A「速达订单」累计视图：优先在独立分支复用现有 Grid，
保持原 LOWER(carrier)=4px 条件、不加日期或发货状态限制；
直接复用填写物流/确认发货/重新审核/同步受控 UI，
取消原操作回跳及重复原表工具。独立 PR/CI 与
Owner 正式站验收未完成前，不得宣称正式发布。
R4-7B「纬狮订单」累计视图继续旧表默认 OFF；
必须等待 R4-7A 正式站 Owner PASS，再独立发布及验收。
最后 R4-8 统一进行九视图系统回归和完整收口。
该进度不覆盖九视图 Compact Workspace 的独立验收表。

**P0 当前量化进度（2026-11-11）：** 九视图共享布局 9/9 已实施；Owner 原型/UAT PASS；合并 SHA `281b429`；类型检查、前端 54/54、Laravel 19/19（230 断言）PASS；Production 原子切换和新 JS 资源 HTTP 200；九个路径的**未登录重定向后** HTTP 检查 9/9 通过。**Production 真实账号内九视图视觉/交互 UAT 尚未完成，不标记全量 PROD_PASS**。详见[发布报告](../60_Codex_Operations/CW-P0-CHINA-Production-Release-20261111.md)。

**实施顺序：** G0 核对九视图和共享组件 → 首视图 Dev 实施/自测 → 复用其余八视图 → 逐视图回归 → Owner 真实 Local/UAT PASS → PR/CI → 合并 → Production 单独授权/验收。

**初步工程估计：** 共享布局/首视图 3–6 有效小时，其余八视图连贯适配与验收 3–6 有效小时，合计约 **6–12 有效小时**（以当前已有共享布局为前提，G0 后修订）。这不是已开始执行或上线承诺。

## 2. 已批准导航入口：滚动改造总清单

下表百分比只描述本次 Compact Workspace **UI 迁移验收进度**，绝不可与菜单的功能实现百分比混为一谈。

| 批次 | 模块 | 入口 | 菜单路径（待运行时核查） | UI 迁移状态 | 下个门禁 |
| --- | --- | --- | --- | --- | --- |

| P1 | 物流 | 待分仓 | /logistics/wait-stock | G0 完成 / G2 代码分支实施中；未验收、未发布 | G3 自动回归 → G4 Owner 真实 UAT → G5 生产单独批准 |
| P0 | 物流 | 国内发货 | /logistics/china | **已部署 · 公共健康 PASS** | 生产登录后九视图视觉复核 |
| P1 | 物流 | 海外仓发货 | /logistics/oversea | 0% / 完整紧凑迁移待盘点；德国天运 R5–R6 仅在既有右上页头操作区复用推单按钮，独立 Dev UAT 待审 | G0 完整布局基线；DE 子功能 G3 → G4 |
| P1 | 物流 | 订单进度及账单导航 V1 | 四个原工作台、账单及费率入口 | 原型已确认，保留原表格和操作 | 真实页面 Owner UAT 待确认，未发布 |
| P1 | 物流 | 已发待单号 | /logistics/awaiting-tracking | 0% / 待盘点 | G0 页面基线 |
| P1 | 物流 | 运输中 | /logistics/in-transit | 0% / 待盘点 | G0 页面基线 |
| P1 | 物流 | 异常订单 | /logistics/exceptions | 0% / 待盘点 | G0 页面基线 |
| P1 | 物流 | 承运商 | /logistics/carriers | 0% / 待盘点 | G0 页面基线 |
| P2 | 同步 | 同步订单 | /sync/orders | 0% / 待盘点 | G0 页面基线 |
| P2 | 同步 | 同步仓库 | /sync/warehouses | 德国天运只读明细增量：G0/G2/G3 PASS（Laravel 56、Vue 7、Typecheck/Build PASS），等待 G4 Owner 实页 UAT；整页 Compact 迁移未验收，Production 未发布 | DE 明细 G3 → G4 Owner 实页 UAT；整页另行 G0 |
| P2 | 同步 | 同步网红 | /sync/kol | 0% / 待盘点 | G0 页面基线 |
| P2 | 同步 | 客户导入 | /sync/customers/import | 0% / 待盘点 | G0 页面基线 |
| P2 | 同步 | 导出平台订单 | /sync/exports | 0% / 待盘点 | G0 页面基线 |
| P2 | 订单 | 客户订单 | /customers/orders | 0% / 待盘点 | G0 页面基线 |
| P2 | 订单 | 网红订单 | /kol/orders | 0% / 待盘点 | G0 页面基线 |
| P2 | 订单 | 外采订单 | /orders/procurement | 0% / 待盘点 | G0 页面基线 |
| P2 | 订单 | 归档清单 | /orders/archive | 0% / 待盘点 | G0 页面基线 |
| P3 | 客户 | 客户列表 | /customers/library | 0% / 待盘点 | G0 页面基线 |
| P3 | 客户 | 客户分组 | /customers/groups | 0% / 待盘点 | G0 页面基线 |
| P3 | 客户 | 公司 | /customers/companies | 0% / 待盘点 | G0 页面基线 |
| P3 | 客户 | 客户订单 | /customers/orders | 0% / 待盘点 | G0 页面基线 |
| P3 | 客户 | 客户导入 | /customers/import | 0% / 待盘点 | G0 页面基线 |
| P3 | 库存 | 库存总览 | /inventory | 0% / 待盘点 | G0 页面基线 |
| P3 | 库存 | 补货断档预警 | /inventory/restock-gaps | DESIGN_PASS / G3 自动回归及隔离浏览器 PASS | G4 Owner 现场确认 / R6 正式发布待完成 |
| P3 | 库存 | 预警设置 V1.1 | /inventory/restock-gaps/settings | DESIGN_PASS / G3 隔离浏览器与回归 PASS | G4 Owner 现场验收及 R5 正式发布待完成 |
| P3 | 库存 | 仓库清单 | /inventory/list | 0% / 待盘点 | G0 页面基线 |
| P3 | 库存 | 产品库存 | /inventory/products | 0% / 待盘点 | G0 页面基线 |
| P3 | 库存 | 批量同步 | /inventory/sync | 0% / 待盘点 | G0 页面基线 |
| P3 | 库存 | 包装与测量 | /inventory/packaging | 0% / 待盘点 | G0 页面基线 |
| P3 | 产品 | 产品列表 | /products/list | 0% / 待盘点 | G0 页面基线 |
| P3 | 产品 | SKU | /products/skus | 0% / 待盘点 | G0 页面基线 |
| P3 | 产品 | SKU别名 | /products/sku-aliases | 0% / 待盘点 | G0 页面基线 |
| P3 | 产品 | 重量证据 | /products/weight-evidence | 0% / 待盘点 | G0 页面基线 |
| P4 | 营销 | 邮件订阅 | /marketing/subscribers | 0% / 待盘点 | G0 页面基线 |
| P4 | 营销 | 群发邮件 | /marketing/newsletters | 0% / 待盘点 | G0 页面基线 |
| P4 | 营销 | 营销活动 | /marketing/campaigns | 0% / 待盘点 | G0 页面基线 |
| P4 | 营销 | 自动化营销 | /marketing/automations | 0% / 待盘点 | G0 页面基线 |
| P4 | 营销 | 优惠促销 | /marketing/promotions | 0% / 待盘点 | G0 页面基线 |
| P4 | 网红 | 红人库 | /kol/library | 0% / 待盘点 | G0 页面基线 |
| P4 | 网红 | 网红订单 | /kol/orders | 0% / 待盘点 | G0 页面基线 |
| P4 | 网红 | 物流进度 | /kol/logistics | 0% / 待盘点 | G0 页面基线 |
| P4 | 网红 | 新增网红 | /kol/library/create | 0% / 待盘点 | G0 页面基线 |
| P4 | 网红 | KOL 审批 | /kol/approvals/kols | 0% / 待盘点 | G0 页面基线 |
| P4 | 网红 | 付费合作审批 | /kol/approvals/collaborations | 0% / 待盘点 | G0 页面基线 |
| P4 | 网红 | 佣金付款审批 | /kol/approvals/payouts | 0% / 待盘点 | G0 页面基线 |
| P4 | 网红 | 合作机会 | /kol/opportunities | 0% / 待盘点 | G0 页面基线 |
| P4 | 网红 | 合作记录 | /kol/collaborations | 0% / 待盘点 | G0 页面基线 |
| P4 | 网红 | 沟通跟进 | /kol/communications | 0% / 待盘点 | G0 页面基线 |
| P4 | 网红 | 样品与发货 | /kol/samples | 0% / 待盘点 | G0 页面基线 |
| P4 | 网红 | 内容与发布 | /kol/content | 0% / 待盘点 | G0 页面基线 |
| P4 | 网红 | 佣金与结算 | /kol/commissions | 0% / 待盘点 | G0 页面基线 |
| P4 | 网红 | AffiliateWP | /kol/affiliatewp | 0% / 待盘点 | G0 页面基线 |
| P4 | 采购 | 采购总览 | /purchase | 0% / 待盘点 | G0 页面基线 |
| P4 | 采购 | 采购文件 | /purchase/files | 0% / 待盘点 | G0 页面基线 |
| P4 | 采购 | 记录 | /purchase/records | 0% / 待盘点 | G0 页面基线 |
| P4 | 会计 | 概览 | /accounting | 0% / 待盘点 | G0 页面基线 |
| P4 | 会计 | 订单利润 | /accounting/order-costs | 0% / 待盘点 | G0 页面基线 |
| P4 | 会计 | 亏损订单 | /accounting/order-costs?profit_status=loss | 0% / 待盘点 | G0 页面基线 |
| P4 | 指南 | 全部教程 | /guides | 0% / 待盘点 | G0 页面基线 |
| P4 | 指南 | 视频教程 | /guides/videos | 0% / 待盘点 | G0 页面基线 |
| P4 | 指南 | 操作手册 | /guides/manuals | 0% / 待盘点 | G0 页面基线 |
| P4 | 设置 | 基础设置 | /settings | 2026-12-05 Owner DESIGN_PASS；统一 VI、表单控件、常用设置七入口、合并版本记录 | G2/G3 实施与测试；待真实 Owner UAT |
| P4 | 设置 | 数据库管理（基础设置内链接，不增加菜单） | /settings/database/ | 2026-12-05 Owner DESIGN_PASS；独立只读详情、复用健康面板 | G2/G3 实施与测试；待真实 Owner UAT |
| P4 | 设置 | 状态设置 | /settings/statuses | Owner 视觉 PASS（2026-11-21）；共享状态配置/序号/名称已在 PR #823 隔离分支实施；仅设置页保留「…」折叠详情，所有订单/物流状态栏移除「…」；R4 Owner 实页 UAT PASS（2026-11-21）；PR #823 Draft，未合并、未发布 | CI 最终复核 → 独立合并授权 → Production 发布门禁 |
| P4 | 设置 | 仓库设置 | /settings/warehouses | 0% / 待盘点 | G0 页面基线 |
| P4 | 设置 | 用户 | /settings/users | 0% / 待盘点 | G0 页面基线 |
| P4 | 设置 | 角色与权限 | /settings/roles-permissions | 0% / 待盘点 | G0 页面基线 |
| P4 | 设置 | 汇率计算 | /settings/fx | 0% / 待盘点 | G0 页面基线 |
| P4 | 设置 | 操作日志 | /settings/audit-logs | 0% / 待盘点 | G0 页面基线 |
| P4 | 设置 | 版本更新 | /settings/changelog | 0% / 待盘点 | G0 页面基线 |
| P4 | 设置 | 备份与迁移 | /settings/backup | 0% / 待盘点 | G0 页面基线 |
| P4 | 仪表盘 | 仪表盘 | /dashboard | 0% / 待盘点 | G0 页面基线 |

### X · 非菜单工作区增量（2026-11-19）

- 页面：`/kol/affiliatewp/tencent-import`（管理员专属、AffiliateWP 页右上角入口；不更改 67 项菜单基线）。
- Compact Workspace：采用已有 `erp-form-page`/卡片密度与页面右上角 Action Zone；安全提醒和校验错误留在表单附近，帮助说明放在主体下方。
- Owner 视觉方案：此前腾讯表格管理员导入预览已获得 Owner 方案确认；代码现处独立 worktree，`npm run build` 与 KOL 自动回归 PASS。**真实 Local/UAT Owner PASS 待完成，未合并、未上线。**
- 非回归：AffiliateWP 原有立即同步／转换／绑定按钮、网红可见范围、订单规则、Global Grid/Workspace Tabs 均保留。

## 3. 里程碑状态定义

| 字段 | 必须记录的内容 |
| --- | --- |
| Scope ID | 如 CW-P0-CHINA、CW-P1-OVERSEA，稳定不变 |
| Baseline | 路由/视图、旧版核心操作、字段、规则和布局 |
| Design | PENDING / OWNER_VISUAL_PASS + Owner 确认日期 |
| Implementation | NOT_STARTED / IN_PROGRESS / DEV_READY / REGRESSION_PASS |
| UAT | PENDING / OWNER_UAT_PASS（不可由 Agent 代签） |
| Git | PR、exact head SHA、CI、合并 SHA |
| Production | NOT_AUTHORIZED / AUTHORIZED / DEPLOYED / PROD_PASS |
| Audit | 最近日期、执行人/Agent、验证证据、影响页面 |

只有取得真实 Production 验证证据才允许标记 PROD_PASS/CLOSED；文档合并只是让设计规则进入仓库，不代表任一页面已改造。

## 4. Roadmap 与后续 Work Packages

1. **CW-GOV-001（本次）**：文档化 Owner 规范，AGENTS.md 引用，建立 67 导航条目 + P0 九视图台账；纯文档，无运行时修改。
2. **CW-P0-CHINA**：国内发货九视图共用 Header/Tabs/Help Footer，功能与视觉逐项回归。必须提前提供真实页面 Owner UAT。
3. **CW-P1-LOGISTICS**：其余 6 个物流入口，同类组件统一处理。
4. **CW-P2-ORDERS-SYNC**：订单 4 + 同步 5 入口，确保状态/权限/同步动作不回归。
5. **CW-P3-CORE-DATA**：客户 5、库存 5、产品 4 入口，配合 Global Grid VI 和表单规范。
6. **CW-P4-REMAINING**：其他入口按使用频率与重要性细分，多批次迭代。
7. **CW-X-CROSS-REPO**：其他项目按自己的 AGENTS.md 明确引入，且不得覆盖自身安全和品牌需求。

任意批次：G0 路由盘点 → G1 Owner 视觉 PASS → G2 Dev → G3 回归 → G4 Owner 真实 UAT PASS → Git 合并 → 单独授权 Production → Prod 验证。禁止跳步和误报。

## 5. 变更日志

- 2026-11-11：Owner 要求待分仓默认启用已存在的 Global Grid、所有业务标签适用，右上角保留旧版切换；对照国内发货补齐可自定义列。实现限于该页面，保留原审批/库存/分仓权限，正式环境需另行授权发布。

| 日期 | 变化 | 结果 |
| --- | --- | --- |
| 2026-11-11 | 以批准的 ERP 菜单生成 67 项导航清单，单列 P0 九视图，明确门禁和优先级 | 规则已合并，分期跟踪有效 |
| 2026-11-11 | CW-P0-CHINA PR #712 合并、全员顶部 Tab 参数保留、九视图正式发布 | 已部署；公网登录/静态资源/未登录路径健康检查 PASS；生产登录后实际视觉待复核 |
| 2026-11-16 | PR #764 双击选中文字与复制，Owner 缩限至国内发货 `pending` 新表、各海外仓 `pending` 新表；共享 Grid 默认关闭，仅两处显式启用 | Dev 隔离 Chrome 两处复制/剪贴板回读 PASS、零物流写入；Owner 真实 Dev 页面 UAT 待验收；不得据此合并或发布 Production |
| 2026-11-17 | 国内发货 `pending` 操作列新增商务「驳回」；沿用理由弹窗与权限，允许尚未实际发货订单撤销 ERP 暂存 Tracking；拆单需全段未发货 | Owner 预览 PASS，独立分支实施与自动测试中；007windows 真实 Dev UAT 待验收；Production 未授权 |
| 2026-11-19 | ERP 合作订单导入 /orders/collaboration：按合作商动态归属、筛选、列表展示；保留原 15 列模板与历史 TINGON 订单 | Owner 方案 PASS、真实 Local/UAT PASS（2026-11-19）；PR #807 已提交并通过自动回归，待合并；Production 未授权 |


## ERP1 统一 VI V1 — B2B 首批（2026-12-03）
规范：ERP1_GLOBAL_VI_V1.md；PR #1045。已获 Owner 方案授权；以下页面须在同一候选版本逐一核验，不因规范生效即视为生产已上线。

| 路由 | 范围 | Owner 真实 UAT | Production |
| --- | --- | --- | --- |
| /b2b | 原件、标准价表、编辑 | 待最终验收 | 待发布 |
| /b2b/dealers | 客户列表、编辑、授权弹窗 | 待最终验收 | 待发布 |
| /b2b/quotes | 专属报价、规则、链接 | 待最终验收 | 待发布 |
| /b2b/approvals | 审核列表、快照、审核操作 | 待最终验收 | 待发布 |
| /orders/collaboration/pricing | 共用内部界面回归 | 待最终验收 | 待发布 |

Dev evidence: isolated Chrome 1500px / 1024px, all five internal routes passed surface and overflow checks; route screenshots captured in private disposable run directory. Existing B2B standard/dealer/partner review, customer-specific SKU/rules, existing share URL and revocation browser regression PASS. Typecheck/build and 30-tab guard PASS. Synthetic UAT data only; actual Owner live inspection and production release remain pending.

Owner-approved menu label adjustment (PR #1045): level-1 code b2b label B2B 业务 → B2B. Runtime and approved baseline updated together; code, URL, route, permission, emoji, order and all children unchanged. MENU_IMPACT: YES; explicit Owner authorization.


## ERP1 B2B V3 已确认 HTML 真实布局复刻（2026-12-04）

Owner PASS 原始 b2b-management-preview-v3.html，指出 #1054 真实页面与原型不一致。仅复刻 B2B 工作区，保留 ERP1 全局壳、原件归档/导出、SKU 身份、动态继承、直接发布、链接与其他业务权限。两个正式品牌链接的数据初始化已独立授权并完成：BYL 41、MOMONII 3，价格与真实原件一致；20 条未匹配不发布，未知商务条件不填。

| 路由 | 实现范围 | Owner 真实 UAT | Production |
| --- | --- | --- | --- |
| /b2b | 品牌标签、始终可见分享区、原件紧凑卡片、直接行内编辑、底部发布 | 待验收 | UI 待发布 |
| /b2b/dealers | 客户列表、卡片式选品、弹窗规则、右侧报价摘要及底部发布 | 待验收 | UI 待发布 |
| /b2b/quotes | 兼容入口、客户链接 | 自动化回归 PASS | 不单独扩展 |
| /b2b/approvals、/orders/collaboration/pricing | 原有合作收费审核回归 | 自动化回归 PASS | 不扩展 |
| /b2b/share/global、/b2b/share/m | 已发布 SKU 精确匹配原件图片回退、加载/失效状态文案 | 待验收 | 图片修复待发布 |

隔离浏览器 1500/1024 px 五路由 PASS；48 PHP tests / 906 assertions，typecheck/build/30 Tab guard PASS。真实原件隔离环境两个品牌 41/3 款，原件与更新版下载 200，全部 44 个公开图片请求 200。未宣称实际 Owner 页面视觉 PASS。保留全局 UI 标准与正式发布门禁；无新增数据库字段、无 ERP2、无新的报价初始化逻辑或模板导出器。

### Tracking Center V1.0 (#1111)
Owner 交互预览 PASS；复用 GlobalGrid/OmsGrid、现有承运商编辑器和 Guides，不改变列表布局或权限。仅增加表格内单号复制、外链查询及配置。真实 Local/Owner UAT、精确 HEAD CI、合并和 Production 仍分别验收。
