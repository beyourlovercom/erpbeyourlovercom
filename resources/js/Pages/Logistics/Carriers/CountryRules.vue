<script setup lang="ts">
import { Head, Link, useForm, router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import CountrySelect from '../../../Components/CountrySelect.vue'
import RegionalRules, { type RegionalRulesData } from './RegionalRules.vue'
import { resolveCountry, searchCountries } from '../../../lib/countryStandard'

type Rule = { key: string; id: number | null; country_code: string; warehouse_code: string; warehouse_name: string; warehouse_active: boolean | null; kind: 'custom' | 'legacy' | 'warehouse_fixed' | 'warehouse_default'; allocation_strategy: string | null; carrier_id: number | null; carrier_name: string; carrier_code: string; carrier_active: boolean; is_active: boolean; effective_carrier: string; service: string | null; service_ready: boolean; has_legacy?: boolean }
const props = defineProps<{ regionalRules: RegionalRulesData; rules: Rule[]; fallback: { carrier: string; service: string | null }; carriers: { id: number; label: string }[]; canOperate: boolean }>()
const base = '/logistics/carriers/country-rules'
const search = ref('')
const scope = ref('all')
const open = ref(false)
const editing = ref<number | null>(null)
const form = useForm({ country_code: '', carrier_id: 0, is_active: true })
const domestic = computed(() => props.rules.filter(r => r.warehouse_code === 'FACTORY'))
const overseasCount = computed(() => new Set(props.rules.filter(r => r.warehouse_code !== 'FACTORY').map(r => r.country_code)).size)
const matches = computed(() => {
  const q = search.value.trim().toLowerCase()
  const exact = resolveCountry(q)
  const codes = new Set(exact && /^[a-z]{2}$/i.test(q) ? [exact.code] : searchCountries(q).map(c => c.code))
  return props.rules.filter(r => (scope.value === 'all' || (scope.value === 'domestic' ? r.warehouse_code === 'FACTORY' : r.warehouse_code !== 'FACTORY')) && (!q || codes.has(r.country_code) || [r.carrier_name,r.carrier_code,r.effective_carrier,r.warehouse_name,r.warehouse_code].some(v=>v.toLowerCase().includes(q))))
})
const duplicate = computed(() => domestic.value.some(r => r.id !== null && r.id !== editing.value && r.country_code === resolveCountry(form.country_code)?.code))
const kinds = {custom:'自定义规则',legacy:'历史固定规则',warehouse_fixed:'海外仓固定规则',warehouse_default:'海外仓默认 · 可选范围'}
const strategies: Record<string,string> = {fixed:'固定分仓策略',physical_zone_then_priority:'按美东/美西分区',de_preferred:'德国仓优先参考',de_cost_gate:'需费用比较',blocked:'默认不使用德国仓'}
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
        <div><p class="mvp-kicker">Country Carrier Rules</p><h2>国家/地区承运商规则</h2><p>统一查看国内固定规则与海外仓承运商规则；自定义规则只影响中国工厂发货。</p></div>
        <div class="mvp-actions"><Link href="/guides/help/country-carrier-rules-v1" class="mvp-button">操作指南</Link><Link href="/logistics/carriers" class="mvp-button">返回承运商</Link><button v-if="canOperate" class="mvp-button mvp-button-primary" @click="start()">＋ 新增规则</button></div>
      </div>
      <RegionalRules :data="regionalRules" :can-operate="canOperate" />
      <div class="mvp-card rule-summary">
        <div><small>国内已设定</small><strong>{{ domestic.length }}</strong><small>国家/地区（含停用记录）</small></div>
        <div><small>海外仓规则覆盖</small><strong>{{ overseasCount }}</strong><small>国家/地区（不代表自动分仓）</small></div>
        <div><small>其他国家 · 中国工厂兜底</small><strong>{{ fallback.carrier }}</strong><small>{{ fallback.service }}</small></div>
      </div>
      <div class="mvp-card rule-toolbar">
        <div class="mvp-actions" role="group" aria-label="规则范围">
          <button v-for="item in [{value:'all',label:'全部'},{value:'domestic',label:'国内'},{value:'overseas',label:'海外仓'}]" :key="item.value" type="button" class="mvp-button" :class="{'mvp-button-primary':scope===item.value}" :aria-pressed="scope===item.value" @click="scope=item.value">{{ item.label }}</button>
        </div>
        <input v-model="search" class="erp-input" placeholder="搜索中文、英文、国家代码或承运商" aria-label="搜索规则">
        <span>显示 {{ matches.length }} / {{ rules.length }} 条</span>
      </div>
      <form v-if="open && canOperate" class="mvp-card rule-form" @submit.prevent="save">
        <h3>{{ editing ? '编辑规则' : '新增规则' }}</h3><p>发货来源：中国工厂。自定义规则优先；停用或删除后恢复历史固定规则或系统兜底。</p>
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
          <thead><tr><th>国家/地区</th><th>发货来源</th><th>承运商 / 服务</th><th>规则类型</th><th>状态 / 适用条件</th><th v-if="canOperate">操作</th></tr></thead>
          <tbody>
            <tr v-for="r in matches" :key="r.key">
              <td>{{ resolveCountry(r.country_code)?.zh }} <small>{{ resolveCountry(r.country_code)?.en }} ({{ r.country_code }})</small></td>
              <td>{{ r.warehouse_name }} <small>{{ r.warehouse_code }}</small></td>
              <td>{{ r.carrier_name || '待人工选择' }}<small v-if="r.carrier_code && r.carrier_code !== r.carrier_name">{{ r.carrier_code }}</small><small v-if="r.effective_carrier !== r.carrier_name">实际生效：{{ r.effective_carrier || '待人工选择' }}</small><small>{{ r.service || '服务待确认' }}</small></td>
              <td>{{ kinds[r.kind] }}<small v-if="r.has_legacy && r.kind==='custom'">保留历史规则兜底</small></td>
              <td>{{ !r.is_active ? '停用 · 使用兜底' : r.warehouse_active === false ? '仓库已停用' : r.warehouse_active === null ? '仓库状态待核对' : !r.carrier_active || !r.service_ready ? '承运商/服务待核对' : '已设定' }}
                <small v-if="r.allocation_strategy">{{ strategies[r.allocation_strategy] || '按既有分仓策略' }}</small>
                <small v-else-if="r.warehouse_code!=='FACTORY'">仅可选范围，非自动分仓</small>
              </td>
              <td v-if="canOperate"><template v-if="r.id!==null"><button class="mvp-button" @click="start(r)">编辑 / 启停</button> <button class="mvp-button" @click="remove(r)">删除</button></template><button v-else-if="r.warehouse_code==='FACTORY'" class="mvp-button" @click="start(r)">自定义</button><small v-else>既有固定配置</small></td>
            </tr>
            <tr v-if="!matches.length"><td :colspan="canOperate ? 6 : 5" class="mvp-empty">暂无匹配规则；未设置的中国工厂订单沿用系统兜底。</td></tr>
          </tbody>
        </table>
      </div>
      <p>海外仓承运商规则只说明选定仓库后使用的承运商，不代表自动分仓资格；保留库存、成本、审核及人工选择等原有约束。</p>
    </section>
  </AuthenticatedLayout>
</template>
<style scoped>
.rule-summary{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px}.rule-summary div{display:grid;gap:4px}.rule-summary strong{font-size:20px}.rule-summary small{color:#64748b}.rule-toolbar{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:16px}.rule-toolbar input{max-width:420px}.rule-form{display:grid;gap:12px;max-width:680px}.rule-form label{display:grid;gap:6px}.rule-form label:has(input[type=checkbox]){display:flex;align-items:center}.mvp-table small{display:block;color:#64748b}
</style>
