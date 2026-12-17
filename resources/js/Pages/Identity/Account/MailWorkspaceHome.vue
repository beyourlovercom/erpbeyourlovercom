<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'

defineProps<{
    state: 'unavailable' | 'offline' | 'ready'
    mailboxes: { id: string; address: string }[]
}>()
</script>

<template>
    <Head title="邮件工作台 · BYL ERP" />
    <AuthenticatedLayout title="邮件工作台" :breadcrumbs="['BYL ERP', '邮件', '邮件工作台']">
        <section class="mvp-page">
            <div class="mvp-page-heading">
                <h1>邮件工作台</h1>
                <Link class="mvp-button" href="/mail/settings">邮箱配置</Link>
            </div>

            <p v-if="state === 'unavailable'">当前 ERP 账号尚未开通邮件工作台。</p>
            <p v-else-if="state === 'offline'">邮箱服务暂不可用，请稍后刷新。</p>
            <p v-else-if="!mailboxes.length">当前账号没有可读取的邮箱，请前往邮箱配置查看。</p>
            <ul v-else aria-label="可读取的邮箱">
                <li v-for="mailbox in mailboxes" :key="mailbox.id">
                    <Link :href="'/mail/workspace/' + mailbox.id">{{ mailbox.address }}</Link>
                </li>
            </ul>
        </section>
    </AuthenticatedLayout>
</template>
