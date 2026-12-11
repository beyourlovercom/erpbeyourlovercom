# ERP Inventory — 补货断档预警 V1.0

Owner design PASS：2026-12-11。范围 ERP1，R1–R4 开发；R5 真实 UAT 与 R6 正式发布独立。

## Business contract

- 复用 WarehouseRestockProjection / IndependentRestock Supply，原 120 天常规备货公式保持不变。
- 仅对 WarehouseMasterRegistry 已确认的海外履约仓计算。US-AMZ 人工分仓、国内工厂、007 统计仓及合作仓本次不变。
- 预计可售库存取 InventoryAvailabilityReader；未知/未确认的可用库存不能当作真实零库存。预测不写库存，不创建补货、调拨、发货或外部仓库请求。
- 运营为已确认备货单或 SCM 批次维护预计可售上架日期，不使用到仓日期冒充。计划日期随已验证的备货→运输关联继承，批次可单独维护；未确认数量及日期不作为确定到货。
- 默认预测窗口使用仓库补货周期，未配置则 50 天（只是预测范围，不是 ETA）；有明确 ETA 时采用已知批次日期。日均需求复用已有 120 天出货统计。
- 一个当前 case / SKU × warehouse，真实风险与操作待办分离。运营明确确认计划后静默；以确认时的绝对日期、缺口、批次证据为基线。
- 累计 ETA 延误 ≥3 天、缺口扩大 ≥20% 且 ≥5 件、异常供货减少/丢失、ETA 丢失、未接受的提前实际缺货、上架逾期或计划复核到期重新待处理。无变化每日扫描不新增提醒。
- 默认预计上架前 7 天复核一次；可自定义日期。ETA 未知时可指定复核日期。真实库存继续以既有系统为准。
- 复用 NotificationPublisher；转入跟进/风险解除时，仅清除本 case 对应未读通知，其他通知保留。使用同一仓库锁、事务、revision 保护与审计记录。
- 页面 /inventory/restock-gaps，默认 needs_action，复用现有 GlobalGrid；入口为库存概览和海外仓异常。无新增菜单基线或权限；读取 inventory.view，操作同时要求 inventory.operate。
- 开关 ERP_RESTOCK_GAP_ENABLED 默认 false。显式启用后北京时间每天 08:00 扫描，也支持已授权运营手动刷新。首次启用先在隔离环境评估初次待办数量。

## Gates

- 设计 PASS：已确认。
- 本轮代码和本地自动测试见 PR；禁止据此声称真实浏览器 UAT 或生产验收完成。
- R5：隔离真实页面（PC/窄屏）、待办/跟进/正常/解除及状态日志、确认与 ETA 修改、全局通知联测；检查实际仓库数据覆盖，预警数量与性能；补充 Guides 图文并核对权限。
- R6：精确提交 CI、Owner live UAT PASS、生产授权、备份、数据库迁移、显式功能启用及读回。生产不自动启用。

