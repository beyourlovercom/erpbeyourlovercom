# ERP1 物流导航整合 V1.0

OWNER_VISUAL_PASS · MENU_IMPACT YES · 物流范围已同步，Owner 真实 UAT 待验收

基线 291d9d1c2db0c17a0130e5520c5a19d4ba193b99。单人复用现有页面 18 工程小时，预留 5 小时。未计入排队、额度不足、Owner 等待和生产执行。未取得原始截图，保留两段未确认文案。

1. R1（3h）同步 menu/APPROVED_MENU.json、erp_shell_navigation、基线测试及变更记录。顺序为待分仓、国内发货、海外发货、订单进度、承运商信息、物流账单、备货。保留现有路由。递归导航、侧栏与容器共用同一归属判断，避免算账与物流同时高亮。
2. R2（4h）切换栏复用 /logistics/ 下 awaiting-tracking（默认）、in-transit、exceptions、tingon。保留 pending、brand、all、sent、stockout、exceptions 及原有查询、工作台、表格、人工操作。保留 pending 重定向和 review、completed、cancelled 旧链接。
3. R3（3h）沿用账单功能开关及 BillingManagerScope 校验，账单链接 /accounting/billing-manager，右上角运费测算 /logistics/rates 单独检查 logistics.view。保留采购外采例外及所有财务操作权限。移除冗余版本标记前核实页面，未确认段落保留。
4. R4（6h）先执行菜单、权限和兼容测试。隔离 SQLite 假数据验证仅物流、仅财务、采购、混合权限及无权限，桌面和窄屏验证刷新、回退、深链、高亮与列偏好。记录候选 SHA、测试输出、浏览器证据及同 SHA CI 链接。
5. R5（2h）列明候选 SHA、差异清单、隔离 UAT 地址、Owner 结论、独立发布许可。发布前记录上一可用版本，以原发布流程回退该版本并验证菜单、旧链接及权限。无批准不得合并或部署。

## 验收记录

- 原型 ERP-Logistics-Navigation-V1-Preview.html 已确认。保留实际 Tingon 六视图的名称和顺序。
- SQLite 隔离 Chrome 从登录和物流菜单进入，检查四工作台、六个 Tingon 深链、账单和费率高亮、仅财务隐藏费率、仅物流无账单且直达 403、采购外采 200 和普通国内 403。新账号没有历史列偏好，未验证真实历史数据。
- 类型检查、构建、工作台构建校验通过。前端 47 项通过。物流工作流本地 200 项跳过 2 项。综合 56 项中的两个已有全局失败涉及 accounting-loss-orders 的 slug 及非物流菜单差异，未修改其他模块。
- 候选 SHA 和 CI 以本分支 PR 为准。无真实 UAT、生产许可前禁止合并发布。
- 生产核对为 erp-exmail-andy-only-pilot-20261217，基线同上。发布前重验 active 指针和 overlay，核实 #1233 及其后合入变更。禁止用裸 main 替换线上目录。若需回退，优先仅反向撤销本 PR 并重新验证，不回退邮件试点或独立成本审核。无数据库迁移。
