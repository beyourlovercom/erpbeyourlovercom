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
