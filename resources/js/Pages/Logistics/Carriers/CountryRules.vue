<script setup lang="ts">
import { Head, Link, useForm, router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import CountrySelect from '../../../Components/CountrySelect.vue'
import { resolveCountry, searchCountries } from '../../../lib/countryStandard'

type Rule = { id: number; country_code: string; carrier_id: number; carrier_name: string; carrier_active: boolean; is_active: boolean }
const props = defineProps<{ rules: Rule[]; carriers: { id: number; label: string }[]; canOperate: boolean }>()
const base = '/logistics/carriers/country-rules'
const search = ref('')
const open = ref(false)
const editing = ref<number | null>(null)
const form = useForm({ country_code: '', carrier_id: 0, is_active: true })
const matches = computed(() => {
  const q = search.value.trim().toLowerCase()
  if (!q) return props.rules
  const codes = new Set(searchCountries(q).map(c => c.code))
  return props.rules.filter(r => codes.has(r.country_code) || r.carrier_name.toLowerCase().includes(q))
})
const duplicate = computed(() => props.rules.some(r => r.id !== editing.value && r.country_code === resolveCountry(form.country_code)?.code))
function start(rule?: Rule) {
  editing.value = rule?.id ?? null
  form.clearErrors()
  form.country_code = rule?.country_code ?? ''
  form.carrier_id = rule?.carrier_id ?? 0
  form.is_active = rule?.is_active ?? true
  open.value = true
}
function save() {
  const country = resolveCountry(form.country_code)
  if (!country || duplicate.value || !form.carrier_id) return
  form.country_code = country.code
  const options = { preserveScroll: true, onSuccess: () => { open.value = false; form.reset() } }
  if (editing.value) form.patch(base + '/' + editing.value, options)
  else form.post(base, options)
}
function remove(rule: Rule) {
  if (window.confirm('删除 ' + rule.country_code + ' 的承运商规则？')) router.delete(base + '/' + rule.id, { preserveScroll: true })
}
</script>

<template>
  <Head title="国家/地区承运商规则 · BYL ERP" />
  <AuthenticatedLayout title="物流" :breadcrumbs="['BYL ERP', '物流', '物流商', '国家/地区承运商规则']">
    <section class="mvp-page">
      <div class="mvp-page-heading">
        <div><p class="mvp-kicker">Country Carrier Rules</p><h2>国家/地区承运商规则</h2><p>仅国内发货：命中特殊规则优先，其他国家沿用现有默认逻辑。</p></div>
        <div class="mvp-actions"><Link href="/guides/help/country-carrier-rules-v1" class="mvp-button">操作指南</Link><Link href="/logistics/carriers" class="mvp-button">返回承运商</Link><button v-if="canOperate" class="mvp-button mvp-button-primary" @click="start()">＋ 新增规则</button></div>
      </div>
      <div class="mvp-card rule-toolbar">
        <input v-model="search" class="erp-input" placeholder="搜索中文、英文、国家代码或承运商" aria-label="搜索规则">
        <span>共 {{ rules.length }} 条 · 启用 {{ rules.filter(r => r.is_active).length }} 条</span>
      </div>
      <form v-if="open && canOperate" class="mvp-card rule-form" @submit.prevent="save">
        <h3>{{ editing ? '编辑规则' : '新增规则' }}</h3>
        <label>国家/地区<CountrySelect v-model="form.country_code" placeholder="例如 香港 / HK / Hong Kong" required /></label>
        <label>指定承运商<select v-model.number="form.carrier_id" class="erp-input" required>
          <option :value="0" disabled>选择承运商</option>
          <option v-if="form.carrier_id && !carriers.some(c => c.id === form.carrier_id)" :value="form.carrier_id">{{ rules.find(r => r.id === editing)?.carrier_name }}（已停用）</option>
          <option v-for="c in carriers" :key="c.id" :value="c.id">{{ c.label }}</option>
        </select></label>
        <label><input v-model="form.is_active" type="checkbox"> 启用规则</label>
        <p v-if="duplicate || Object.keys(form.errors).length" class="mvp-error">{{ duplicate ? '该国家/地区已有规则，请编辑原规则。' : Object.values(form.errors).join('；') }}</p>
        <div class="mvp-actions"><button type="button" class="mvp-button" @click="open = false">取消</button><button class="mvp-button mvp-button-primary" :disabled="form.processing || duplicate || !resolveCountry(form.country_code) || !form.carrier_id">保存规则</button></div>
      </form>
      <div class="mvp-table-wrap">
        <table class="mvp-table">
          <thead><tr><th>国家/地区</th><th>国家代码</th><th>指定承运商</th><th>状态</th><th v-if="canOperate">操作</th></tr></thead>
          <tbody>
            <tr v-for="r in matches" :key="r.id">
              <td>{{ resolveCountry(r.country_code)?.zh }} <small>{{ resolveCountry(r.country_code)?.en }}</small></td>
              <td>{{ r.country_code }}</td><td>{{ r.carrier_name }}</td>
              <td>{{ !r.is_active ? '停用' : r.carrier_active ? '启用' : '承运商已停用 · 需人工处理' }}</td>
              <td v-if="canOperate"><button class="mvp-button" @click="start(r)">编辑 / 启停</button> <button class="mvp-button" @click="remove(r)">删除</button></td>
            </tr>
            <tr v-if="!matches.length"><td :colspan="canOperate ? 5 : 4" class="mvp-empty">暂无匹配规则</td></tr>
          </tbody>
        </table>
      </div>
      <p>未启用或未配置的国家/地区继续使用原有规则。人工确认、已发货订单及海外仓不受影响。</p>
    </section>
  </AuthenticatedLayout>
</template>
<style scoped>
.rule-toolbar{display:flex;align-items:center;justify-content:space-between;gap:16px}.rule-toolbar input{max-width:420px}.rule-form{display:grid;gap:12px;max-width:680px}.rule-form label{display:grid;gap:6px}.rule-form label:has(input[type=checkbox]){display:flex;align-items:center}.mvp-table small{display:block;color:#64748b}
</style>
