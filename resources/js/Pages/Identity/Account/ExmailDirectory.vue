<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'

const props = defineProps<{
  entries?: Record<string, string>; canManage?: boolean; entry?: string; source?: string; settings?: boolean
  staff?: { id: number; name: string }[]
  bindings?: { user_id: number; entry: string }[]
}>()
const form = useForm({ user_id: '', entry: '', previous_entry: '' })
function edit(binding: { user_id: number; entry: string }) {
  form.user_id = String(binding.user_id)
  form.previous_entry = binding.entry
  form.entry = binding.entry
}
function save() {
  form.post('/exmail/settings/bindings', { preserveScroll: true, onSuccess: () => form.reset() })
}
function revoke(binding: { user_id: number; entry: string }) {
  if (window.confirm('撤销此员工的邮箱入口权限？不会删除或移动邮件。')) {
    router.delete('/exmail/settings/bindings/' + binding.user_id + '/' + binding.entry, { preserveScroll: true })
  }
}
</script>

<template>
  <Head title="邮箱总览 · BYL ERP" />
  <AuthenticatedLayout title="企业邮箱" :breadcrumbs="['BYL ERP', '邮件', settings ? '邮箱配置' : '邮箱总览']">
    <section class="mvp-page">
      <div class="mvp-page-heading">
        <h1>{{ settings ? '邮箱配置' : entry ? '企业邮箱 / ' + entry : '邮箱总览' }}</h1>
        <Link v-if="settings || entry" class="mvp-button" href="/exmail">返回邮箱总览</Link>
        <Link v-else-if="canManage" class="mvp-button" href="/exmail/settings">邮箱配置</Link>
      </div>
      <template v-if="settings">
        <p>只绑定现有 ERP 员工的入口。多个入口可以共用一个真实邮箱，不增加同步任务。</p>
        <form @submit.prevent="save">
          <label>ERP 员工
            <select v-model="form.user_id" required :disabled="Boolean(form.previous_entry)"><option value="">选择员工</option><option v-for="user in staff" :key="user.id" :value="String(user.id)">{{ user.name }}</option></select>
          </label>
          <label>邮箱入口
            <select v-model="form.entry" required><option value="">选择入口</option><option v-for="(physical, key) in entries" :key="key" :value="key">{{ key }}{{ key !== physical ? ' → ' + physical : '' }}</option></select>
          </label>
          <button class="mvp-button" :disabled="form.processing">{{ form.previous_entry ? '保存改绑' : '添加人员绑定' }}</button>
          <button v-if="form.previous_entry" type="button" class="mvp-button" @click="form.reset()">取消改绑</button>
          <p v-if="Object.keys(form.errors).length" role="alert">{{ Object.values(form.errors).join('；') }}</p>
        </form>
        <ul><li v-for="binding in bindings" :key="binding.user_id + '-' + binding.entry">
          {{ props.staff?.find(user => user.id === binding.user_id)?.name }} · /exmail/{{ binding.entry }}
          <button type="button" class="mvp-button" @click="edit(binding)">改绑</button>
          <button type="button" class="mvp-button" @click="revoke(binding)">撤销</button>
        </li></ul>
      </template>
      <template v-else-if="entry"><p v-if="source !== entry">与 {{ source }} 共用邮箱来源。</p><p>此邮箱尚未接入。原邮件工作台保持不变。</p></template>
      <ul v-else-if="Object.keys(entries ?? {}).length">
        <li v-for="(physical, key) in entries" :key="key"><Link :href="'/exmail/' + key">{{ key }}</Link><span v-if="physical !== key"> · 共用 {{ physical }}</span></li>
      </ul>
      <p v-else>当前没有已授权入口。</p>
    </section>
  </AuthenticatedLayout>
</template>
