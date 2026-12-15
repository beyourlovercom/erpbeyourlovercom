<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import TicketDetailBody from './TicketDetailBody.vue'
import type {TicketDetailProps} from './ticketDetailTypes'
const props=defineProps<TicketDetailProps>()
</script>
<template>
<Head :title="ticket.number+' · 工单中心'"/>
<AuthenticatedLayout title="工单详情" :breadcrumbs="['BYL ERP','工单中心',ticket.number]">
<div class="erp-form-page"><div class="erp-form-content"><TicketDetailBody :key="ticket.id" v-bind="props"/></div></div>
</AuthenticatedLayout>
</template>
