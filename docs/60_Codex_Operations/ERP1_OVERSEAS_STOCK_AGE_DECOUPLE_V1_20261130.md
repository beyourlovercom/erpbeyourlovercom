# ERP1 海外仓库存、履约及库龄财务解耦 V1

- Owner 2026-11-30 授权统一修复 ERP1；不涉及 ERP2。
- 基线：de55a7e67bb4f0e72a581a2c3a9a90fa417494dc。
- 执行：GPT_WEB / US Mac 独立 worktree；VERIFICATION_TIER=MILESTONE_RELEASE。
- 范围：世迈仓可用库存、预留、库存同步；复用 DE authoritative physical；不改变其他仓已验证库存规则。
- 生产证据：US-SM snapshot #28 记录 Pillow-blue/green/grey = 4/3/7，未知库龄也是 4/3/7，ERP 可用均为 0。DE snapshot #74 历史批次状态 blocked，不等同于独立 physical proof 未写入。其他仓抽查差异与 provider 可用量/ERP 预留一致。

## 业务契约

1. 实物层：当前可信 API 物理量和可用量、对应仓库和已验证 SKU 身份。US-SM 与 DE 共享独立物理写入服务。保持预留、旧 lot、费用记录原样。
2. 履约层：以实物量和 provider 可用量扣 ERP 预留的保守上限为准；未知库龄不再参与库存展示和订单预留判定。未知身份、缺失/错误/不完整来源、真实锁定仍拦截；单 SKU 隔离；现有外部创建禁令和重复推单保护不变。
3. 财务层：现有 lot/aging/历史消耗 reconciliation 独立保留，不能伪造日期或把财务阻塞标记为财务成功。US-SM 旧 FIFO apply 生产入口禁止；DE 已有独立 physical proof 沿用。
4. US-SM 新鲜度：沿用同步配置周期的两倍作为库存分配 proof 的最长有效窗口，最少 120 秒；原有 outbound 120 秒 fresh gate 不放宽。异常来源使最新 proof 失效；下一次有效 apply 恢复。定时同步配置原来关闭，正式发布时必须检查并恢复经批准的同步周期后执行首次可信 API 读写；否则旧 proof 过期应显示不可自动分配，不得以历史数量顶替。
5. 生产零迁移；不写真实订单，不批量释放历史库存；pillow 主 SKU 与 VP676A 必须依据有效实时 API scope、SKU identity 和 quantity 独立判断，不直接使用历史数量。

## 验收

- 模拟 Pillow 4/3/7 和两个未知 SKU：真实 CLI entry point 可独立更新三个 SKU，原 lot 不变；异常来源关闭 proof，恢复后重新可用，过期不授权。
- 实际订单预留服务：未知库龄可预留；仓库锁定和 ERP 预留不得重复释放，提交保留物理镜像。
- DE physical proof、US-NY、CA、MorePlus、库存超期报告、仓库出库回归。
- US Mac SQLite 253 tests / 2129 assertions PASS；精确候选前端构建 PASS（workspace tabs verifier）。
- 正式前：完整 CI、Owner Dev UAT、单独生产发布批准；核对自动同步开关；正式 API 新鲜快照、3 个 SKU 可用量、旧 lot/fee 不变、真实异常 SKU 保持隔离。发布后再写 canonical changelog；未发布不写已上线记录。


## 正式 API 范围校验发现及修复

PR #982 正式版本 f86f715d 已部署；Owner 明确批准受控正式验收代替独立 Dev。首次世迈仓 apply 返回 OMS_WAREHOUSE_SCOPE_MISMATCH，库存写入被安全拦截。只读完整分页：旧请求 whCode=Yangfan 返回 51 条，Yangfan 29、XIAOYU 22。Xlwms 综合库存接口文档镜像（2026-11-03 schema）定义 whCodeList（字符串、多个仓库逗号分隔），不是 whCode。改用 whCodeList 后，真实只读严格分页：Yangfan 29 条、Hannover 63 条、US01 25 条，所有行仓库代码精确匹配且数量校验通过。Pillow-blue/green/grey API 可用 4/3/7，锁定均 0。修复只涉及综合库存读接口两个调用点，保留严谨 parser、分页、身份和锁定保护；不得混仓过滤后绕开原有范围验证。
