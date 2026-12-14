<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import {label} from './ticketWorkbenchLabels'
type Row={category:string;responsibility:string;total:number;sku?:string}
defineProps<{rows:Row[];productRows:Row[]}>()
</script>
<template><Head title="产品质量分析 · BYL ERP"/><AuthenticatedLayout title="产品质量分析" :breadcrumbs="['BYL ERP','工单中心','产品质量分析']"><div class="erp-form-page"><div class="erp-form-content"><div class="erp-form-header-row"><div><h1 class="erp-form-title">产品质量分析</h1><p class="erp-form-subtitle">当前仅统计累计归因记录数，不是投诉单数或真实故障率。销售分母、日期区间及月度报表尚未接入。</p></div><div class="erp-form-header-actions page-header-actions"><Link href="/ticket-os" class="erp-btn erp-btn-secondary">全部工单</Link></div></div><article class="erp-form-card"><h2 class="erp-form-card-title">关联 SKU 的问题记录（最多200组）</h2><table><thead><tr><th>SKU</th><th>问题分类</th><th>责任方</th><th>记录数</th></tr></thead><tbody><tr v-for="(r,i) in productRows" :key="i"><td>{{r.sku}}</td><td>{{label(r.category)}}</td><td>{{label(r.responsibility)}}</td><td>{{r.total}}</td></tr><tr v-if="!productRows.length"><td colspan="4">暂无数据</td></tr></tbody></table></article><article class="erp-form-card"><h2 class="erp-form-card-title">未定位商品的问题记录</h2><table><thead><tr><th>分类</th><th>责任</th><th>记录数</th></tr></thead><tbody><tr v-for="(r,i) in rows" :key="i"><td>{{label(r.category)}}</td><td>{{label(r.responsibility)}}</td><td>{{r.total}}</td></tr><tr v-if="!rows.length"><td colspan="3">暂无数据</td></tr></tbody></table></article></div></div></AuthenticatedLayout></template>
<style scoped>table{width:100%;border-collapse:collapse;text-align:left}th,td{padding:9px;border-bottom:1px solid #dfe5e7}</style>
