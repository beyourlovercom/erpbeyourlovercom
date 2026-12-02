# ERP1 Manual Fulfillment Freedom V2 — 员工自主履约

2026-12-01，北京时间。Owner 已批准启动，ERP1 only。基线 main 7f176012；正式运行版本 PR #1023；工作区独立。PR #1025 费用审核、#1026 合作订单通知正在独立推进，禁止覆盖。复用 #1005 人工接管与 #1014 已验证取消跨仓服务，不重复开发。开发和模拟验收不是正式发布或真实订单处理。

## R1 审计与原则
| 范围 | 实际入口 / 根因 | 目标 |
|---|---|---|
| 共用 | AllocationDispatchFence：接管标记、退役身份、revision；WarehouseExceptionResolution：特定 pre-create 恢复 | 区分当前执行与历史；提供可行动的恢复入口，不删除流水 |
| MorePlus | ShipOutProductionBatchService candidateIds 排除所有 attempt；PendingFulfillmentReallocationService 将所有非取消 batch item 作为 veto | 已证实未 CREATE 的历史预检跳过不应阻断已确认取消的跨仓；同仓真重推独立关闭 |
| 美东 | UsNyOutboundBatchPreview 历史 attempt、UsNyOutboundBatch guarded 将 queued/processing/uncertain 统一处理 | 区分正在执行、已接单、已知预检失败和结果未知；复用已存在的 recovery 与 readback |
| 德国 | DeTianyunOutboundBatchService 仅认可带 recovery 的旧 attempt | 员工能直接执行既有 pre-CREATE 恢复；既有 OMS 继续核对 |
| 世迈 | WarehouseBatchDispatch claim/reconcileExisting 与 SingleOrderPreview | 已存在/未知结果走原单查询；独立人工履约入口 |
| 加拿大 | CanadaOutboundBatch guarded 持久参考号与状态；snapshot 捕获所有异常为泛化原因 | 明确已接单、未知、预检失败；保留真实 provider ref |
| 国内 | DomesticDispatchEligibility 当前业务状态、费用审核、库存/冻结；DomesticReviewDecisionService 历史履约记录 | 无历史-only 永久 veto；保留实际出库、明确人工冻结与费用审核 |
| 页面 | Oversea/Show.vue batch preview 直接 join 英文 blocker code | 中文原因+下一步+诊断码；未知码不要伪造原因 |

## R2–R6 执行边界
R2：以实际证据分型，先处理已知 pre-CREATE skip（终态批次、无 provider ID），不得将 timeout/unknown/active claim 误归类。后续按每仓已验证的 provider contract 实现同业务身份、显式恢复，不以历史记录为永久 veto。R3：提供员工可操作的原单查询、改仓、恢复审核、人工发货、合法重新提交入口；保留角色/管理员费用审核和当前目标仓审核。R4：中文原因与操作指引，保留诊断码，禁止裸英文；复用统一 Grid、反馈与紧凑布局。R5：使用隔离 fixture 验证所有五仓/国内、已接单、预检失败、超时、取消、并发、旧回读、库存/财务、权限与真实订单身份；真实业务只读核对，实际写入另按授权。R6：CI 全绿、Owner Dev UAT、受控发布、Changelog、员工 SOP。

案例证据：K26113010-007A 原母单有已完成批次的本地地址预检 skipped（未创建仓库单）与后续 provider_cancelled，子单 provider_cancelled；已知旧预检不应掩盖新鲜的母子取消证明。仍须验证取消无出库、唯一原单、库存、费用审核与权限。不得直接修改该真实订单或批次历史。MorePlus 真重推继续关闭。

## 第一阶段开发回执（未发布）
- 新 P0 草案已写入本分支 AGENTS.md。R1 初步审计覆盖五仓及国内；R2 首个可验证问题已修复：终态批次且无仓库 ID 的 skipped 记录不再单独阻断已核验取消的原单跨仓。仍拒绝执行中、缺失批次或具有未核实仓库 ID 的 skip。历史原样保留。
- R3 部分：现有 MorePlus 唯一原 A 子单已核验取消转美东服务开放为授权员工工作台操作「核验转美东」。后端重新验证完整母子取消、权限、revision、库存和费用审核；不创建仓库订单。未解决所有根单、多子单或其他仓库的通用恢复。
- R4 部分：美东、德国、加拿大批次预检中文化并保留诊断码；已有世迈/MorePlus 中文结果机制保留。未知码明确提示核查，未宣称所有异常已覆盖。
- 本地联合后端 307 项 / 4992 断言，前端 96 项，vue-tsc 和正式构建（30 Tab verifier）通过。新增测试含禁止无权限、未确认、过期 revision、未知批次及模拟 OMS GET，无真实供应商 POST。未完成 Owner Dev UAT、生产发布及全仓通用重复推送契约验证。

## 第二阶段开发回执（未发布）
- R2：世迈仅已知本地 pre-create 阻断可由员工解除；保留原尝试、核对 OMS 字段及原仓身份，未知结果不因重复点击变成可重推。复用美东、德国、加拿大及 MorePlus 已有恢复服务；实际同仓重推授权保持原状。
- R3：原始 A/B/C 子单尚未外部建单且经员工核对时，统一支持 US-LA、US-NY、US-SM、DE、CA、FACTORY 双向选择；保留订单、母子关系、原仓流水与其他履约，按现有费用审核及目标仓审核执行，不直接推仓。海外异常表和订单详情提供入口。审批重新核验 revision 与历史证据。
- R4：异常列表显示中文处理指引，加拿大预检保留已知具体诊断码，未知原因不伪造。
- 本地：三组后端 212 项 / 3587 断言；另组六个类 254 项 / 4107 断言（工作台类重复覆盖，不合计为独立用例）；前端订单与海外仓 193 项；类型检查与正式构建 PASS。修复旧表格弹窗挂载问题并复测。
- 尚未完成：所有仓已实际建单后取消/未知结果的统一同号恢复及跨仓契约，独立根单同身份跨仓；这些不能由无证据的本地历史释放替代。R2–R4 继续开放，R5/R6 尚未验收。未改生产数据或开启 MorePlus 真重推。


## Owner 决策更新：ERP1 Manual First V3（2026-12-01，北京时间）

原腾讯共享文档的员工自主判断是业务基线。#1028 不再以「先拦截、后增加解除白名单」为总体设计；沿用已有代码成果，按 M1–M7 收口。人工选择权是最高**业务**标准，并不授权虚构真实履约事实或跳过独立费用审核/权限/接口契约。所有普通异常要有员工自主推进路径。

| 阶段 | 交付及验收 |
|---|---|
| M1 | 全局拦截登记：订单详情、列表、分仓、审核、库存、物流草稿/单号、导出、仓库推送/恢复、确认真实发货、官网同步；覆盖全部有效仓、订单类型、母子单及相关员工岗位。按「普通提醒/独立约束/真实仓库拒绝」分型，每条记录文件、入口、实际原因、操作路径、测试。 |
| M2 | 普通历史、自动推断、库存估计、自动分仓和默认值限制降级为中文提醒；人工提交有效值不得被旧记录拦死；缺少真实必需值可修正。 |
| M3 | 统一员工操作优先契约：本地保存、原身份改仓/恢复审核、人工接管、导出、真实物流确认。已实际提交或未知结果使用各仓已验证契约和人工核对路径；不因接口限制封死本地业务操作。 |
| M4 | 删除重复/冲突的普通业务 veto；UI、服务、队列一致。保留原始订单及流水，防止自动同步覆盖明确人工决定；禁止通用 bypass flag、无差别删除校验。 |
| M5 | 所有有效仓、订单类型、岗位联合验收。模拟库存为零、同步失败、历史预检、取消、单号已存在、旧审核、API 不可用；员工能修改/选择/处理。对权限、费用审核、真实出库、并发、库存账实、接口必需字段做负面回归。 |
| M6 | P0 规则、员工中文 SOP、拦截清单与实际测试结果入库；每项保留的硬约束注明独立理由。 |
| M7 | 最新 main 联合 CI、Dev UAT、明确发布授权、ERP1 受控发布与生产回归；不扩展 ERP2。 |

### M1 初始定位（非全量完成）
- ShipmentService.php：草稿保存把美东/加拿大已推送或待核实一并禁用；确认发货有 out_of_stock、pending_allocation 等推断状态检查。区分保存真实信息与额外外部发货，检查每个分支。
- OverseaWarehouseReviewService.php：历史尝试、历史物流、队列状态及已审核状态可能阻止恢复审核；区分实际履约事实和历史/投影。
- PendingFulfillmentReallocationService.php：当前原子单的通用未提交改仓及 MorePlus 取消专项仍有证据/身份限制；继续设计根单及已提交原身份恢复，不增加逐单白名单。
- AllocationDispatchFence.php：区分当前提交、实际权限/费用约束与历史/人工接管对本地业务操作的影响。
- DomesticDispatchEligibility.php、OrderWarehouseRouting.php：核查国内导出、分仓及状态规则；不将自动判断当作员工决策。
- 扫描 app/Modules/{Logistics,Orders,Inventory} 中含 abort_if/abort_unless 或 409 HttpException 的文件，当前初始匹配 96 个文件（不是 96 条不合理拦截；尚未逐条分类）。需进一步包含前端 disabled、条件渲染、队列过滤、非 abort 验证和自动覆盖路径。

当前阶段为设计规范已写入分支 + M1 初始审计；M2–M7 未完成。已有第二阶段的 212/254 后端、193 前端测试只证明当时覆盖场景，不代表 V3 完成。本次不修改生产订单、数据库或外部仓库请求，不开启 MorePlus 实际重推。

### 2026-12-02 Owner 确认：风险确认即执行
统一交互为「具体中文风险提示 → 取消 / 确认风险并执行 → 实际结果」。有权限员工确认当前订单及当前操作的普通业务风险后，前后端均不得针对同一已确认风险再次拦截、追加普通审核或要求 GPT/数据库介入。适用发货、官网同步、推送、可能重复订单、分仓、审核、导出及人工保存；自动任务不得代替员工确认。独立费用审核、明确人工冻结、权限、并发、真实事实与接口契约仍按 V3 执行；外部失败如实反馈，保留本地处理路径，MorePlus 实际 API 重推仍关闭。
M5 新加强制验收：每个普通风险分别验证未确认不执行、确认后实际业务执行、同一风险不重复拦截、实际失败不伪报成功、操作人/北京时间/风险与结果入审计；不同订单及后台任务不得复用确认。必须测试发货、同步、推送及疑似重复四大场景的前端和后端一致性。不将文档提交视为功能完成。

### Manual First V3 — 第一批统一确认机制开发回执（2026-12-02）
- M1：进一步核对 ShipmentService、AssistedFulfillmentService、OverseaWarehouseReviewService、DomesticInlineTrackingController、DomesticDispatchEligibility、各仓批次守卫和官网同步冲突入口；已识别本地真实信息登记与外部提交保护混用的问题。96 个初筛文件的全量逐条分类尚未完成。
- M2/M3：新增 ManualBusinessRisk / ManualBusinessRiskRequired 和共享前端 withManualBusinessRisk。确认凭证绑定员工、订单、具体动作、提交值、当前事实及风险，有效期 10 分钟；只重试一次，取消则不继续，普通 409 不会自动转换成风险确认。
- 首批实际接入：海外仓 JSON Tracking 单字段保存。美东/加拿大历史已提交或未知结果不再单独禁止人工登记 Tracking。确认后仅保存真实单号及操作人，不改原仓/渠道/SKU/库存/OMS 历史。未确认无写入，正在执行中的批次、重复关联单号、权限、费用审核和其他独立约束保持原样。外部提交与实际发货确认仍使用原有独立契约；不得宣称本次已解除这些入口的所有限制。
- M4：合入 main 405ecaea（合作订单通知 #1026），无冲突；修正上一 CI 失败的 OverseaWarehouseWorkbenchTest 格式检查。未删除独立门禁或使用全局 bypass flag。
- M5 部分：本地后端 129 项/3099 断言，前端 198 项、类型检查、生产前端构建（30-tab verifier）通过。后端专项涵盖两仓、无权限、跨账号/动作/单号复用、当前提交锁、原始批次保留与零外部请求。前端确认/取消/一次重试测试通过。
- 剩余：全局拦截清单、发货状态与真实库存记账、国内导出/登记、官网同步、各仓同号重推/取消改仓、普通根单改仓等，继续复用统一契约。M1–M5 尚未整体验收，PR 保持 draft。未改正式系统及真实订单，MorePlus 真重推仍关闭。
