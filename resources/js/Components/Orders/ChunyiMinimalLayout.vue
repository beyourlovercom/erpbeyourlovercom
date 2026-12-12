<script setup lang="ts">
import {Link,usePage} from '@inertiajs/vue3'
import {computed} from 'vue'
import ChunyiWorkspaceTabs from './ChunyiWorkspaceTabs.vue'
const props=withDefaults(defineProps<{active:string;external?:boolean;canImport?:boolean;canPrice?:boolean;canAccounting?:boolean;dealerName?:string;prefix?:string;base?:string}>(),{external:false,canImport:false,canPrice:false,canAccounting:false,dealerName:"春意",prefix:"CY",base:"/orders/collaboration/cy"})
const page=usePage()
const name=computed(()=>((page.props.auth as {user?:{name:string}}|undefined)?.user?.name??''))
</script>
<template>
<div class="cy-shell">
<header class="cy-header"><div class="cy-identity"><span class="cy-mark">{{prefix}}</span><div><h1>{{dealerName}}合作工作台</h1><small>BYL ERP · 经销商</small></div></div><div class="cy-user">{{name}} <Link v-if="external" href="/logout" method="post" as="button" class="mvp-button">退出登录</Link><Link v-else href="/orders/collaboration" class="mvp-button">返回 ERP</Link></div></header>
<ChunyiWorkspaceTabs :dealer-name="dealerName" :base="base" :active="props.active" :can-import="external||canImport" :can-price="external||canPrice" :can-accounting="external||canAccounting" :can-settings="external||(canImport&&page.props.canManageDealerWoo===true)"/>
<slot/>
</div>
</template>
<style scoped>
.cy-shell{min-height:100vh;background:#f6f7fa;padding:24px;max-width:1800px;margin:auto;color:#242b3a;box-sizing:border-box}.cy-header,.cy-identity,.cy-user{display:flex;align-items:center;gap:14px}.cy-header{justify-content:space-between;margin-bottom:20px}.cy-mark{background:#47365f;color:white;font-weight:700;padding:12px;border-radius:8px}.cy-header h1{font-size:22px;margin:0}.cy-header small{color:#64748b;font-size:12px}.cy-user{flex-wrap:wrap;justify-content:flex-end}@media(max-width:600px){.cy-shell{padding:12px}.cy-header h1{font-size:17px}.cy-header{align-items:flex-start}}
</style>
