<script setup lang="ts">
import { ref } from 'vue'
import { router } from '@inertiajs/vue3'

type Rule = { region: 'us' | 'other'; product_ids: number[]; title: string; chinese_title: string; evidence: string }
const props = defineProps<{ rules: Rule[]; canEdit: boolean }>()
const open = ref(false)
const saving = ref(false)
const error = ref('')
const draft = ref<(Omit<Rule, 'product_ids'> & { ids: string })[]>([])
const begin = () => {
  draft.value = props.rules.map(({product_ids, ...rule}) => ({...rule, ids: product_ids.join(', ')}))
  error.value = ''
  open.value = true
}
const add = () => draft.value.push({region:'us', ids:'', title:'', chinese_title:'', evidence:''})
const save = () => {
  error.value = ''
  const rules = draft.value.map(({ids, ...rule}) => ({...rule, product_ids:ids.split(/[,，\s]+/).filter(Boolean).map(Number)}))
  if (rules.some(r => !r.product_ids.length || r.product_ids.some(id => !Number.isSafeInteger(id) || id < 1))) {
    error.value = '请输入有效的产品 ID（逗号分隔）'
    return
  }
  saving.value = true
  router.patch('/logistics/carriers/4PX/customs-rules', {rules}, {
    preserveScroll: true,
    onSuccess: () => { open.value = false },
    onError: e => { error.value = String(Object.values(e)[0] || '保存失败') },
    onFinish: () => { saving.value = false },
  })
}
</script>
<template>
  <section class="speeda-customs-rules">
    <div class="rule-heading">
      <div><h3>申报规则</h3><p>SKU 独立配置优先；集中分类规则匹配已核实商品，自动读取适用的实际成交价值。</p></div>
      <button v-if="canEdit" type="button" class="mvp-button" @click="begin">维护申报规则</button>
    </div>
    <p v-if="!rules.length">暂无已核实的集中申报规则。</p>
    <div v-else class="rules-list"><div v-for="(rule,i) in rules" :key="i">
      <strong>{{ rule.region === 'us' ? '美国' : '其他国家' }} · {{ rule.title }} / {{ rule.chinese_title }}</strong>
      <p>产品 ID：{{ rule.product_ids.join('、') }} · 估价方式：核实后的本单 USD 成交价值</p>
      <p>{{ rule.evidence }}</p>
    </div></div>
    <p class="rule-note">不设置固定低值；赠品、非 USD 订单和缺少核实依据的商品继续人工核对。未核实的历史申报记录不能作为自动出单依据。</p>
    <div v-if="open" class="rule-editor" role="dialog" aria-label="维护申报规则">
      <div v-for="(rule,i) in draft" :key="i" class="rule-fields">
        <label>目的地区域<select v-model="rule.region" class="erp-input"><option value="us">美国</option><option value="other">其他国家</option></select></label>
        <label>适用产品 ID（逗号分隔）<input v-model="rule.ids" class="erp-input" placeholder="产品详情页 URL 中的 ID"></label>
        <label>英文真实品名<input v-model="rule.title" class="erp-input" maxlength="255"></label>
        <label>中文真实品名<input v-model="rule.chinese_title" class="erp-input" maxlength="255"></label>
        <label class="basis">已核实的分类依据<textarea v-model="rule.evidence" class="erp-input" maxlength="500" rows="2"></textarea></label>
        <button type="button" class="mvp-button" :disabled="saving" @click="draft.splice(i,1)">移除规则</button>
      </div>
      <p v-if="error" role="alert">{{ error }}</p>
      <div class="rule-actions">
        <button type="button" class="mvp-button" :disabled="saving" @click="add">增加规则</button>
        <button type="button" class="mvp-button" :disabled="saving" @click="open=false">取消</button>
        <button type="button" class="mvp-button mvp-button-primary" :disabled="saving" @click="save">保存申报规则</button>
      </div>
    </div>
  </section>
</template>
<style scoped>
.speeda-customs-rules{border:1px solid var(--erp-border,#dfe5e5);border-radius:8px;padding:16px;margin:12px 0}
.rule-heading,.rule-actions{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.rule-heading h3{margin:0 0 6px;font-size:16px}.speeda-customs-rules p{font-size:13px;margin:6px 0;overflow-wrap:anywhere}
.rule-note{color:#65756f}.rules-list>div,.rule-fields{border-top:1px solid #dfe5e5;padding:12px 0}
.rule-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.rule-fields label{display:grid;gap:4px;font-size:13px}.basis{grid-column:1/-1}
.rule-fields input,.rule-fields select,.rule-fields textarea{width:100%;min-width:0}
@media(max-width:760px){.rule-fields{grid-template-columns:1fr}}
</style>
