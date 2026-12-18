<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import ExmailWorkspace from './components/ExmailWorkspace.vue'

defineProps<{
  placeholder: { key:string; name:string; address:string; description:string; sourceLabel?: string|null; status:'not_configured'|'unavailable' }
  canSwitch: boolean
}>()
const folders = [
  {id:'inbox',label:'收件箱'},
  {id:'sent',label:'已发送',disabled:true},
  {id:'outbox',label:'发送记录',disabled:true},
]
</script>
<template>
  <Head :title="placeholder.name + ' 邮箱 · BYL ERP'" />
  <AuthenticatedLayout :title="placeholder.name + ' 邮箱'" :breadcrumbs="['BYL ERP','邮件',placeholder.name]">
    <ExmailWorkspace :title="placeholder.name" :address="placeholder.address"
      :subtitle="placeholder.description" :folders="folders" folder="inbox" :rows="[]"
      :capabilities="{}" :can-select="false"
      :empty-text="placeholder.status==='not_configured'?'邮箱尚未接入，邮件列表为空。':'当前没有此邮箱的已启用连接。'"
      :unavailable="{sync:'邮箱尚未接入',compose:'邮箱尚未接入'}">
      <template #header-actions><Link v-if="canSwitch" class="exmail-button" href="/mail?view=mailboxes">切换邮箱</Link></template>
      <template #alerts><p class="placeholder-note">{{ placeholder.status==='not_configured'?'尚未接入':'暂不可用' }}<span v-if="placeholder.sourceLabel"> · {{ placeholder.sourceLabel }}</span></p></template>
    </ExmailWorkspace>
  </AuthenticatedLayout>
</template>
<style scoped>
.placeholder-note{border:1px solid #efddbb;background:#fff4de;color:#885610;border-radius:8px;padding:7px 10px;margin:4px 0;font-size:12px}
.exmail-button{border:1px solid #e1e9e4;border-radius:7px;background:#fff;color:#182723;padding:4px 8px;font-size:12px;text-decoration:none}
</style>
