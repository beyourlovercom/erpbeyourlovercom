<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
defineProps<{tabs?:{key:string;label:string;href:string}[];active:string}>()
</script>
<template>
 <nav v-if="tabs?.length" aria-label="产品参数中心" class="parameter-center-nav">
  <Link v-for="tab in tabs" :key="tab.key" :href="tab.href" :class="{active:tab.key===active}" :aria-current="tab.key===active?'page':undefined">{{tab.label}}</Link>
 </nav>
</template>
<style scoped>
.parameter-center-nav{display:flex;gap:4px;flex-wrap:wrap;border-bottom:1px solid #cdd7db;margin:0 0 14px;padding:0 0 1px}.parameter-center-nav a{padding:9px 14px;font-size:13px;color:#51616d;text-decoration:none;border-bottom:2px solid transparent}.parameter-center-nav a.active{color:#237b76;font-weight:600;border-color:#237b76}
</style>
