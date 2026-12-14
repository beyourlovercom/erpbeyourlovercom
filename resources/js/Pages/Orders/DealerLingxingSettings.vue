<script setup lang="ts">
import {Head,Link} from '@inertiajs/vue3'
import ChunyiMinimalLayout from '../../Components/Orders/ChunyiMinimalLayout.vue'
import DealerLingxingSettings from '../../Components/Orders/DealerLingxingSettings.vue'
defineProps<{workspace:{key:string;name:string;prefix:string;base:string};external:boolean;canImport:boolean;canPrice:boolean;canAccounting:boolean;lingxingConnection:{configured:boolean;verified_at:string|null;expires_at:string|null}}>()
</script>
<template>
 <Head :title="workspace.name+' · 设置'"/>
 <ChunyiMinimalLayout :dealer-name="workspace.name" :prefix="workspace.prefix" :base="workspace.base" active="settings" :external="external" :can-import="canImport" :can-price="canPrice" :can-accounting="canAccounting">
  <main class="settings">
   <h2>设置</h2>
   <p class="source">销售渠道：Amazon · ERP 系统：领星</p>
   <DealerLingxingSettings :base="workspace.base" :connection="lingxingConnection"/>
   <Link :href="workspace.base+'/import'">返回订单导入</Link>
  </main>
 </ChunyiMinimalLayout>
</template>
<style scoped>
.settings{max-width:760px;margin:0 auto}.settings h2{font-size:18px;margin:14px 0}.source{font-size:13px;color:#64748b;margin:0 0 14px}
</style>
