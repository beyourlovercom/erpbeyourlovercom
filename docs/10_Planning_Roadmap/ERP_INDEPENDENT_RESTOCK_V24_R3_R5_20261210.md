# ERP1 备货 V2.4 — R3–R5 加拿大仓入库及标签

- R3：007windows 使用实际 BarTender 10.1 SR4 build 2961 输出 9.4 兼容文件。强制校验 CompatibleVersion=9.4 / ArchiveVersion=88411。隔离样本生成、自动重新打开、PDF 50×30 mm 与 SHA256 通过；未覆盖正式 Windows worker，工厂 9.4 SR3 实际打开、打印仍需一次验收。
- R4：仅最终 V2 实际箱数据。验证每箱 SKU、数量、仓库已审核 SKU 映射、运输方式及重量尺寸。创建接口 grl.wms.inbound.create；先查 fu.wms.inbound.getlist。已存在同参考号且全部明细一致则关联；对不同参考号的历史手工入库可显式提供正式 IC 号并完整核对。持久化一次性提交 claim；异常后只查不重发，未知或不匹配不允许生成箱唛。默认生产开关关闭，仅允许独立授权的单笔 canary。生产只读检查加拿大 ERP 单 ID 4 仍 arranged，无最终 V2，不进行真实创建。
- R5：单一 POST 标签入口返回 PDF 或 202/Retry-After。优先官方 LABEL_BOX_L2，再尝试 L1（业务拒绝时）；同一待生成 URL 加密保留并下载重试，约 330 秒后自动兜底。正式箱码和逐箱明细来自 API。PDFium/ZXing 逐页独立验证；官方文件原字节保存；生成版矢量 Code128，350×350 pt，全 SKU 明细，缓存 SHA256。未推断原仓标签内部 A/B/C 分组语义。当前原仓两种规格返回 com_err_044，无真实官方文件下载成功回执。正式 PDF URL 域名白名单和 Python 运行路径需部署配置；备用生产启用须先完成仓库实体扫码认可。员工不负责选择来源，R8 页面接入需自动按 202 Retry-After 轮询。
- 新增 ca_restock_inbounds 表（每订单最多一条；PDF 8 MiB 上限），已有入库关联不可直接取消 ERP 单，避免外部单据孤立。R10 需备份与迁移，生产代码和数据库未修改。
- 隔离回归：61 PHP / 992 断言，5 Node 核心测试，真实 11 箱测试 PDF 逐页独立解码通过；GitHub CI 尚待精确 HEAD 验证。模拟创建成功和超时不重复写入通过，非真实仓库写入。R6 SKU 标签、R7 worker 调用、R8 页面及 ZIP、R9 扩展重试及异常、R10 发布仍待执行。
