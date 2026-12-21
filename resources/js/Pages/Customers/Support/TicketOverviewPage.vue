<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import TicketOverviewGrid from './TicketOverviewGrid.vue'
defineProps<{overview:InstanceType<typeof TicketOverviewGrid>['$props']['overview'];report:InstanceType<typeof TicketOverviewGrid>['$props']['report']}>()
</script>
<template>
<Head title="工单总表"/>
<AuthenticatedLayout title="工单总表" :breadcrumbs="['BYL ERP','工单中心','工单总表']">
<div class="erp-form-page"><div class="erp-form-content">
 <div class="erp-form-header-row overview-header"><h1 class="erp-form-title">工单总表</h1><div class="overview-links"><Link href="/ticket-os/reports" class="erp-btn erp-btn-secondary">周/月报表</Link><Link href="/ticket-os" class="erp-btn erp-btn-secondary">返回工单中心</Link></div></div>
 <TicketOverviewGrid :overview="overview" :report="report"/>
</div></div>
</AuthenticatedLayout>
</template>
<style scoped>.overview-header{margin-bottom:4px}.overview-links{display:flex;gap:7px;flex-wrap:wrap}</style>
