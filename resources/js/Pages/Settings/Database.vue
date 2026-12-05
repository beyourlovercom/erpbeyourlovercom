<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import DatabaseHealthPanel from '../../Components/Settings/DatabaseHealthPanel.vue'
type Health = InstanceType<typeof DatabaseHealthPanel>['$props']['health']
defineProps<{health:Health}>()
</script>

<template>
  <Head title="数据库管理 · BYL ERP" />
  <AuthenticatedLayout title="数据库管理" :breadcrumbs="['BYL ERP','设置','基础设置','数据库管理']">
    <section class="mvp-page database-page">
      <div class="mvp-page-heading database-heading">
        <h2>数据库管理</h2>
        <Link href="/settings" class="mvp-button">← 返回基础设置</Link>
      </div>
      <DatabaseHealthPanel :health="health" />
    </section>
  </AuthenticatedLayout>
</template>

<style scoped>
.database-page{max-width:1120px;margin:0 auto}.database-heading{margin:0 0 var(--byl-space-12);min-height:44px;flex-wrap:wrap}.database-heading h2{margin:0}
</style>
