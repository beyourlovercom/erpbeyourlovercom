<script setup lang="ts">
import {Link} from '@inertiajs/vue3'
withDefaults(defineProps<{active:string;canImport?:boolean;canPrice?:boolean;canAccounting?:boolean;canSettings?:boolean;dealerName?:string;base?:string}>(),{canImport:true,canPrice:true,canAccounting:true,canSettings:false,dealerName:"春意",base:"/orders/collaboration/cy"})

</script>
<template>
<nav class="cy-workspace-tabs" :aria-label="dealerName+'工作台'">
<Link v-if="canImport" :href="base+'/import'" :class="{active:active==='import'}">导入 / 复制订单</Link>
<Link :href="base+'/order'" :class="{active:active==='order'}">{{dealerName}}订单列表</Link>
<Link v-if="canPrice" :href="base+'/price'" :class="{active:active==='price'}">合作报价</Link>
<Link v-if="canPrice" :href="base+'/inventory'" :class="{active:active==='inventory'}">合作库存</Link>
<Link v-if="canAccounting" :href="base+'/accounting'" :class="{active:active==='accounting'}">财务结算</Link>
<Link v-if="canSettings" :href="base+'/settings'" :class="{active:active==='settings'}">设置</Link>
<Link v-if="base==='/orders/collaboration/mtzn'" :href="base+'/guide'" :class="{active:active==='guide'}">使用教程</Link>
</nav>
</template>
<style scoped>
.cy-workspace-tabs{display:flex;gap:6px;border-bottom:1px solid #dfe3eb;overflow:auto;white-space:nowrap;margin-bottom:16px}.cy-workspace-tabs a{padding:12px 16px;font-weight:600;color:#596579;text-decoration:none;border-bottom:2px solid transparent}.cy-workspace-tabs a.active{color:#6751a6;border-color:#6751a6;background:#f6f3fb}
</style>
