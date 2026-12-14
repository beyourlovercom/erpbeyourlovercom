<script setup lang="ts">
import {Head,Link} from '@inertiajs/vue3'
import ChunyiMinimalLayout from '../../Components/Orders/ChunyiMinimalLayout.vue'
defineProps<{workspace:{key:string;name:string;prefix:string;base:string};external:boolean;canImport:boolean;canPrice:boolean;canAccounting:boolean;canConfigureWoo:boolean}>()
</script>
<template>
<Head :title="workspace.name+' · 使用教程'"/>
<ChunyiMinimalLayout :dealer-name="workspace.name" :prefix="workspace.prefix" :base="workspace.base" active="guide" :external="external" :can-import="canImport" :can-price="canPrice" :can-accounting="canAccounting">
<main class="guide">
<header class="intro"><small>MTZN · 经销商专属 · V1.0</small><h2>使用教程</h2><p>从网站接入、订单同步到发货查询，按以下步骤操作。</p></header>
<nav class="contents" aria-label="教程目录"><a href="#workflow">工作台入门</a><a href="#woocommerce">REST API 获取与配置</a><a href="#orders">订单同步与审核</a><a href="#faq">常见问题</a></nav>
<section id="workflow"><h3>01 · 工作台入门</h3><dl><dt>导入 / 复制订单</dt><dd>按页面支持的方式导入订单，或读取已配置的 WooCommerce 订单。</dd><dt>订单列表</dt><dd>查看本经销商订单、发货状态及已有物流单号。</dd><dt>合作报价 / 合作库存</dt><dd>查看有效合作报价、合作 SKU 和可用库存；库存可能随业务变化。</dd><dt>财务结算</dt><dd>查看本经销商结算信息；未确认的费用以双方最终核对为准。</dd><dt>设置</dt><dd>配置自己的 WooCommerce 网站连接。</dd></dl></section>
<section id="woocommerce"><h3>02 · WooCommerce REST API 获取与配置</h3><p>适用对象：MTZN 网站管理员。通常无需额外插件，无需提供 WordPress 管理员密码。</p><ol>
<li><strong>登录网站后台</strong><p>打开贵司 HTTPS 网站的 /wp-admin/，确认 WooCommerce 已安装并启用。</p></li>
<li><strong>进入 REST API 页面</strong><div class="path">WooCommerce → 设置（Settings）→ 高级（Advanced）→ REST API</div><p>点击「添加密钥」（Add key）或「创建 API 密钥」。</p></li>
<li><strong>创建独立只读密钥</strong><dl><dt>描述（Description）</dt><dd>MTZN - BeYourLover ERP</dd><dt>用户（User）</dt><dd>建议使用具备所需订单读取权限的专用接口账号。</dd><dt>权限（Permissions）</dt><dd>Read / 读取（只读），不要选择 Write 或 Read/Write。</dd></dl><p>点击「生成 API 密钥」（Generate API key）。</p></li>
<li><strong>获取并保存密钥</strong><p>复制完整 Consumer Key（ck_ 开头）与 Consumer Secret（cs_ 开头）。Secret 通常只在生成时完整显示一次；请安全保存。</p></li>
<li><strong>在 ERP 中填写</strong><p>进入本工作台「设置」，填写网站 HTTPS 根域名、Consumer Key、Consumer Secret；先测试连接，成功后勾选启用读取并保存设置。首次绑定后域名更换须联系管理员。</p><Link v-if="canConfigureWoo" class="mvp-button mvp-button-primary" :href="workspace.base+'/settings'">前往接口设置</Link></li>
<li><strong>核对合作 SKU</strong><p>确认网站实际商品及变体 SKU 与当前合作报价一致。测试连接不等于已导入订单。</p></li>
</ol><aside>密钥仅通过 ERP 设置安全录入，不要放入聊天、邮件、截图或网址。WooCommerce 原生 Read 权限并非 SKU 级权限，ERP 在持久化前筛选合作 SKU；若需要 API 层严格隔离其他订单，请先联系双方技术人员。</aside><p><a href="https://woocommerce.com/document/woocommerce-rest-api/" target="_blank" rel="noopener noreferrer">WooCommerce 官方参考</a></p></section>
<section id="orders"><h3>03 · 订单同步与审核</h3><ol><li>进入「导入 / 复制订单」，选择 WooCommerce，手动同步订单。</li><li>系统只保留符合当前合作 SKU 的商品行。非合作商品不进入发货业务。</li><li>在订单右侧选择「通过审核」或「拒绝发货」。拒绝后可重新通过；已通过订单不会重复创建。</li><li>审核通过后，订单才进入 ERP 分仓及履约流程；在订单列表查看后续发货及物流信息。</li></ol><p>当前版本不启用自动同步或官网回写。来源订单或报价发生变化时，请重新同步后审核。</p><Link v-if="external||canImport" :href="workspace.base+'/import'" class="mvp-button">前往订单导入</Link></section>
<section id="faq"><h3>04 · 常见问题</h3><dl><dt>找不到 REST API 菜单</dt><dd>确认 WooCommerce 已启用，登录账号具有管理 API 权限。</dd><dt>连接失败（401 / 403）</dt><dd>核对密钥、用户权限及防火墙是否拦截认证请求。</dd><dt>接口不存在（404）</dt><dd>核对 HTTPS 根域名和固定链接设置，固定链接不应使用「朴素」。</dd><dt>密钥丢失或泄露</dt><dd>撤销旧密钥，重新生成只读密钥；在设置中同时更新两项密钥。</dd><dt>为何同步不到某个订单？</dt><dd>检查来源订单付款及状态、退款情况、合作 SKU 是否匹配，并查看同步提示。</dd></dl></section>
</main>
</ChunyiMinimalLayout>
</template>
<style scoped>
.guide{max-width:920px;margin:auto;color:#242b3a;line-height:1.75}.intro{margin:12px 0 20px}.intro small{color:#6751a6;font-weight:600}.intro h2{font-size:25px;margin:6px 0}.guide p{margin:8px 0;color:#526174}.contents{display:flex;flex-wrap:wrap;gap:12px;margin-bottom:16px}.contents a,.guide a:not(.mvp-button){color:#6751a6;text-decoration:underline}section{background:#fff;border:1px solid #dfe3eb;border-radius:8px;padding:22px;margin:0 0 16px;scroll-margin-top:16px}h3{font-size:17px;margin:0 0 12px}dt{font-weight:600;margin-top:8px}dd{margin:0;color:#526174}ol{list-style:decimal;padding-left:22px}li{margin:10px 0}.path,aside{background:#f6f3fb;padding:12px;border-radius:6px;overflow-wrap:anywhere}aside{font-size:13px;margin:16px 0;color:#51446c}@media(max-width:600px){section{padding:15px}.intro h2{font-size:20px}}
</style>
