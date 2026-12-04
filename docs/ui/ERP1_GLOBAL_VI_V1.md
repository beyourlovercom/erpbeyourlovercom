# ERP1 统一视觉设计标准 V1.0
Rule ID: ERP1_GLOBAL_VI_P0_V1 · Owner approved · Mandatory · 2026-12-03

## 1. 范围
所有 ERP1 新增和修改的后台业务页面及子页面。旧页面随实际工作逐步迁移，不启动全站重构，不改变 ERP2、公开 Share、业务逻辑及权限。复用现有设计资产，不新增组件库。

## 2. 唯一视觉来源
| 项目 | 标准（现有 tokens.css） |
| --- | --- |
| 主题背景 / 卡片 | --byl-canvas (#eef2f4) / --byl-surface (#fff) |
| 主色 / 悬停 | --byl-accent (#277d78) / --byl-accent-hover (#174b50) |
| 正文 / 次级文本 | --byl-text (#20313b) / --byl-text-secondary (#667881) |
| 边框 | --byl-border-subtle / --byl-border-control |
| 字体 | --byl-font-sans；12/14px正文，20–24px主标题，14–18px区块标题 |
| 间距 | 4/8/12/16px 优先 |
| 圆角 / 阴影 | --byl-radius-md / --byl-radius-xl / --byl-shadow-card |
| 控件 | --byl-control-min-height (36px)，现有 mvp-button / mvp-button-primary |
| 状态 | --byl-status-bg / --byl-status-ink；警示与错误语义明确，非仅颜色区分 |

使用语义 token 以兼容当前主题。局部 CSS 仅用于必要业务布局；不得自行建立新 VI。已批准组件中的遗留固定颜色逐步归一，不为本次规范重写所有 CSS。

## 3. 页面规则
唯一主标题与右上操作区；白色主题表面卡片、轻边框、统一留白。主要操作显著，次操作低权重；控件有明确名称、焦点、禁用反馈。列表优先 GlobalGrid；保留已批准的紧凑表格契约，含图片的商品行可适度增高。长规格、说明按需展开，主清单优先。表单分组、字段有标签，弹窗尺寸适配，状态/空态/错误清楚。紧凑不等于拥挤；窄屏不隐藏业务入口或横向溢出整个页面。普通说明移至页脚，阻断错误就近展示。

## 4. 验收
所有受影响路由逐一打开，检查列表、详情、编辑、审核、弹窗、空态与权限可见性；桌面和窄屏检查布局、对比度及滚动；保存真实浏览器证据。沿用现有 Owner 视觉方案与真实 UAT 门禁。未获得 Owner 真实 UAT PASS 不标记视觉验收通过；CI 不是视觉验收。生产发布单独授权。同步维护页面迁移台账。
既有规范继续有效：BYL_COMPACT_WORKSPACE_V1.md、AGENTS.md 的 Form Design Standard、Page Header Action Zone、Global Data Grid VI V1.1、Owner Visual Approval/UAT Gate。

## 5. 首批 B2B
/b2b、/b2b/dealers、/b2b/quotes、/b2b/approvals；共享内部组件亦影响 /orders/collaboration/pricing，必须回归。客户 Share 页面保持原样。PR #1045；仅界面与治理，不修改 API/DB/业务。
