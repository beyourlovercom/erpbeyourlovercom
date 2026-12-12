# ERP1 补货断档预警 V1.0 — 正式发布证据

- 2026-12-11 北京时间，Owner 在对话中明确人工验收 PASS 并授权正式发布 PR #1137。隔离 Chrome 完整操作 PASS；不声称 GPT 已亲自观察 Owner 实时页面操作。
- 精确 head 0a3f3915446da04fd37dfb8e6c1451407de9e828 CI 13/13，main 合并 b16ab756bce9b7785f50107951a9eff8fdeeef2e。最新生产 PR1140 受控增量 28 个非测试文件；并行 PR1141 不纳入。
- 专项备份 pre-pr1137-20261211/erp-db-20261211-221621-750847-ac0e7e02.sql.gz，46,599,976 bytes，SHA256 df6ba96a23efc201b7d7d159a036ad329cca14373cdabb204eb81826cd3c107f，完整 gzip 482,149,445 bytes 解压核验。新增两表迁移 batch 147。回滚 symlink rollback-before-restock-gap-pr1137-20261211。原 env 单独留档；回滚不自动删除新增业务记录。
- Production current: erp1-restock-gap-pr1137-b16ab756-20261211。正式 30 Tab build 与在线资源 PASS，健康/登录200、未认证保护302。启用 feature flag 后调度北京时间每天08:00；scheduler、default queue、shipout-batch queue 已验证新 cwd。
- 实际首轮只读预检：113候选、17未知库存、20初始待办、20正常在途、4接收者。正式首轮40记录、80站内通知；第二次总量仍80。正式列表 service 20条待办、6条最近记录。教程 restock-gap-v1 正式发布、幂等复核、4张图200。
- 首次员工日常处置待员工执行，不造假正式确认操作、不修改真实库存、订单、外部物流、客户邮件。未声称正式已登录浏览器人工操作；受保护路由 HTTP 302 与列表服务只读核对均通过。保留之前的17个未知库存数据核对边界。
