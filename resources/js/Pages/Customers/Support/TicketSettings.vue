<script setup lang="ts">
import {Link} from '@inertiajs/vue3'
import {ref} from 'vue'
const sla=ref('')
const auto=ref(false)
</script>
<template>
<div class="erp-form-header-row"><div><h1 class="erp-form-title">工单设置</h1><p class="erp-form-subtitle">独立 Ticket OS · 邮件连接状态、工单规则及系统维护</p></div><div class="erp-form-header-actions page-header-actions"><Link href="/ticket-os" class="erp-btn erp-btn-secondary">返回工单中心</Link></div></div>
<article class="erp-form-card"><h2 class="erp-form-card-title">腾讯企业邮箱 / Mail Center</h2><div class="settings-grid"><label>服务连接状态<input class="erp-input" disabled value="待接入"/></label><label>企业邮箱<input class="erp-input" disabled placeholder="由 Mail Center 管理"/></label><label>IMAP 主机及端口<input class="erp-input" disabled placeholder="由 Mail Center 管理"/></label><label>SMTP 主机及端口<input class="erp-input" disabled placeholder="由 Mail Center 管理"/></label><label>邮箱凭据<input class="erp-input" disabled placeholder="工单中心不接收邮箱密码"/></label></div><p>邮箱配置、加密凭据及收发测试由独立 Mail Center 管理，不在 Ticket OS 重复建设。</p><button class="erp-btn erp-btn-secondary" disabled>测试连接（待接入）</button></article>
<article class="erp-form-card"><h2 class="erp-form-card-title">工单处理规则</h2><div class="settings-grid"><label>首次回复 SLA（小时，界面预览）<input v-model="sla" type="number" min="1" class="erp-input" placeholder="尚未配置"/></label><label>报表时区<input class="erp-input" disabled value="Asia/Shanghai · 北京时间"/></label><label><span><input v-model="auto" type="checkbox"/> 优先按会话归档已有工单（预览）</span></label></div><p>规则尚未接入后台，不保存临时编辑，不启动自动归档或 SLA 任务。关闭工单不会修改订单或触发退款/补发。</p><button class="erp-btn erp-btn-primary" disabled>保存处理规则（待接入）</button></article>
<article class="erp-form-card"><h2 class="erp-form-card-title">系统维护</h2><p>生产数据维护、备份、权限及服务启停沿用 ERP 管理流程。此处不提供原型中的清空或重置业务数据按钮。</p></article>
</template>
<style scoped>.settings-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px}.settings-grid label{display:grid;gap:5px}</style>
