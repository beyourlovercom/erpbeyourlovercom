<script lang="ts">
export type RegionalRulesData = {
  protected: {key:string;label:string;country_code:string;state_code:string;postal_prefixes:string[];territory_code:string|null;action:'factory_compare'|'manual_compare'}[]
  military: {state_codes:string[];city_codes:string[]}
  custom: {id:number;country_code:string;province_state:string;postal_prefix:string;action:'factory_compare'|'manual_compare';is_active:boolean}[]
}
</script>
<script setup lang="ts">
import { computed,ref } from 'vue'
import { useForm,router } from '@inertiajs/vue3'
import CountrySelect from '../../../Components/CountrySelect.vue'
import { resolveCountry, searchCountries } from '../../../lib/countryStandard'

const props = defineProps<{ data: RegionalRulesData; canOperate:boolean }>()
const base='/logistics/carriers/regional-rules'
const filter=ref('')
const opened=ref(false)
const editing=ref<number|null>(null)
const form=useForm({country_code:'',province_state:'',postal_prefix:'',action:'factory_compare',is_active:true})
const actions={factory_compare:'优先核实中国工厂后比价',manual_compare:'人工比价 · 不预设优先仓'}
const rows=computed(()=>{
  const q=filter.value.trim().toLowerCase()
  const codes=new Set(searchCountries(q).map(c=>c.code))
  const fixed=props.data.protected.map(r=>({key:r.key,id:null as number|null,label:r.label,country:r.country_code,territory:r.territory_code,state:r.state_code,postal:r.postal_prefixes.join(' / '),action:actions[r.action],active:true,protected:true}))
  const military={key:'military',id:null,label:'美国军事地址',country:'US',territory:null,state:props.data.military.state_codes.join(' / '),postal:'—',action:'强制美国仓（'+props.data.military.city_codes.join(' / ')+'）',active:true,protected:true}
  const custom=props.data.custom.map(r=>({key:'custom:'+r.id,id:r.id,label:resolveCountry(r.country_code)?.zh??r.country_code,country:r.country_code,territory:null,state:r.province_state,postal:r.postal_prefix,action:actions[r.action],active:r.is_active,protected:false}))
  return [military,...fixed,...custom].filter(r=>!q || codes.has(r.country) || !!r.territory&&codes.has(r.territory) || [r.label,r.country,r.territory??'',r.state,r.postal,r.action].some(v=>v.toLowerCase().includes(q)))
})
function start(id?:number){
  const r=props.data.custom.find(r=>r.id===id)
  editing.value=r?.id??null
  form.clearErrors()
  form.country_code=r?.country_code??''
  form.province_state=r?.province_state??''
  form.postal_prefix=r?.postal_prefix??''
  form.action=r?.action??'factory_compare'
  form.is_active=r?.is_active??true
  opened.value=true
}
function save(){
  const c=resolveCountry(form.country_code)
  if(!c||(!form.province_state.trim()&&!form.postal_prefix.trim()))return
  form.country_code=c.code
  const options={preserveScroll:true,onSuccess:()=>{opened.value=false;form.reset()}}
  if(editing.value)form.patch(base+'/'+editing.value,options)
  else form.post(base,options)
}
function remove(id:number){
  if(window.confirm('删除该区域规则？'))router.delete(base+'/'+id,{preserveScroll:true})
}
</script>
<template>
  <section class="mvp-card regional-rules" aria-label="州省及邮编区域规则">
    <div class="regional-heading">
      <div><h3>特殊地区规则 · V1.2</h3><p>州/省、邮编条件命中后要求人工比价。仅提示优先核实中国直发，不保证低价或服务可用。</p></div>
      <button v-if="canOperate" class="mvp-button mvp-button-primary" type="button" @click="start()">＋ 新增区域规则</button>
    </div>
    <input v-model="filter" class="erp-input regional-filter" placeholder="搜索国家、州、省、邮编前缀" aria-label="搜索区域规则">
    <form v-if="opened && canOperate" class="regional-form" @submit.prevent="save">
      <h4>{{ editing?'编辑区域规则':'新增区域规则' }}</h4>
      <label>国家/地区<CountrySelect v-model="form.country_code" placeholder="例如 US / United States" required /></label>
      <label>州/省<input v-model="form.province_state" class="erp-input" placeholder="例如 Hawaii / HI" aria-label="区域州省"></label>
      <label>邮编前缀<input v-model="form.postal_prefix" class="erp-input" placeholder="例如 967（保留前导零）" aria-label="区域邮编前缀"></label>
      <p>州/省或邮编至少一项；两项都填写时必须同时匹配。系统保护规则不会被自定义规则覆盖。</p>
      <label>比价策略<select v-model="form.action" class="erp-input"><option value="factory_compare">{{actions.factory_compare}}</option><option value="manual_compare">{{actions.manual_compare}}</option></select></label>
      <label><input v-model="form.is_active" type="checkbox"> 启用区域规则</label>
      <p v-if="Object.keys(form.errors).length" class="mvp-error">{{Object.values(form.errors).join('；')}}</p>
      <div class="mvp-actions"><button type="button" class="mvp-button" @click="opened=false">取消</button><button class="mvp-button mvp-button-primary" :disabled="form.processing||!resolveCountry(form.country_code)||(!form.province_state.trim()&&!form.postal_prefix.trim())">保存区域规则</button></div>
    </form>
    <div class="mvp-table-wrap">
      <table class="mvp-table"><thead><tr><th>国家/地区</th><th>州/省</th><th>邮编前缀</th><th>策略</th><th>状态</th><th v-if="canOperate">操作</th></tr></thead>
        <tbody>
          <tr v-for="r in rows" :key="r.key">
            <td>{{r.label}}<small>{{r.country}}{{r.territory?' / '+r.territory:''}}</small></td>
            <td>{{r.state||'不限'}}</td><td>{{r.postal||'不限'}}</td><td>{{r.action}}<small v-if="r.protected && r.key!=='military'">任一条件命中即复核；冲突时不预设优先仓</small></td>
            <td>{{r.protected?'系统保护':r.active?'启用':'停用'}}</td>
            <td v-if="canOperate"><template v-if="r.id!==null"><button class="mvp-button" @click="start(r.id)">编辑区域 / 启停</button> <button class="mvp-button" @click="remove(r.id)">删除区域</button></template><small v-else>不可覆盖</small></td>
          </tr>
          <tr v-if="!rows.length"><td :colspan="canOperate?6:5" class="mvp-empty">暂无匹配区域规则</td></tr>
        </tbody>
      </table>
    </div>
    <p>军事地址始终优先；州与邮编冲突时人工核对。区域规则不修改订单地址、不新增仓库服务范围、不触发发货。</p>
  </section>
</template>
<style scoped>
.regional-rules{display:grid;gap:12px}.regional-heading{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap}.regional-heading h3{margin:0}.regional-heading p,.regional-rules>p{color:#64748b;font-size:12px;margin:6px 0}.regional-filter{max-width:440px}.regional-form{display:grid;gap:8px;max-width:680px}.regional-form label{display:grid;gap:6px}.regional-form label:has(input[type=checkbox]){display:flex;align-items:center}.mvp-table small{display:block;color:#64748b}
</style>
