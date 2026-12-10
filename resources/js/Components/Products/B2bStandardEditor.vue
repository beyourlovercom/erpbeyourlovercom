<script setup lang="ts">
import {ref} from 'vue'
import axios from 'axios'
import {router} from '@inertiajs/vue3'
const props=defineProps<{product:Record<string,any>;standard:{dropshipping_markup?:string;revision_id:number|null;published:Record<string,any>|null;pending:Record<string,any>|null;pending_revision_id:number|null;can_edit:boolean;reviewed_at:string|null}}>()
const editing=ref(false),busy=ref(false),error=ref(''),note=ref('')
const fields={msrp:'MSRP (USD)',wholesale_price:'Wholesale Price (USD)',distributor_price:'Distributor Price (USD)'} as const
const draft=ref({msrp_source:'manual',msrp:'',wholesale_price:'',distributor_price:'',specifications:'',features:''})
function edit(){const row=props.standard.published;draft.value={msrp_source:row?.msrp_source??'manual',msrp:String(row?.msrp??''),wholesale_price:String(row?.wholesale_price??''),distributor_price:String(row?.distributor_price??''),specifications:row?.specifications??'',features:row?.features??''};editing.value=true;error.value='';note.value=''}
async function submit(){if(!window.confirm('确认保存并发布 B2B 价格？通用报价将同步更新。'))return;busy.value=true;error.value='';try{await axios.post('/b2b/data/product/'+props.product.id+'/submit',{base_revision_id:props.standard.revision_id,...draft.value,msrp:draft.value.msrp_source==='www'?'0':draft.value.msrp,refresh_www:draft.value.msrp_source==='www'});editing.value=false;note.value='标准价表已保存并发布。';router.reload({only:['b2bStandard']})}catch(e:any){error.value=e.response?.data?.message??'提交失败'}finally{busy.value=false}}
</script>
<template>
<section class="b2b-product-prices">
<h3>WWW 官网价格</h3><p>Regular Price：{{product.regular_price??'—'}} · Sale Price：{{product.sale_price??'—'}}</p>
<h3>B2B 标准价格与商务参数</h3><p>与 B2B 标准价表使用同一已发布版本，不重复保存价格。V{{standard.revision_id??'—'}} · {{standard.reviewed_at??'尚未发布'}}</p>
<div v-if="standard.pending_revision_id">标准价表已有历史待处理版本 V{{standard.pending_revision_id}}，请先在标准价表处理后继续修改。</div>
<p v-if="!editing">MSRP 来源：{{standard.published?.msrp_source==='www'?'WWW 原价（发布快照）':'独立维护'}} <template v-if="standard.published?.www_msrp_evidence">· {{standard.published.www_msrp_evidence.observed_at}}</template></p>
<p v-if="!editing&&standard.published?.msrp_source==='www'&&product.regular_price!=null&&Number(product.regular_price)!==Number(standard.published?.msrp)">官网最近同步原价与已发布 MSRP 不一致；请读取官网并确认发布。</p><label v-if="editing">MSRP 来源<select v-model="draft.msrp_source" aria-label="MSRP 来源"><option value="manual">独立维护</option><option value="www">跟随 WWW 原价（提交时读取官网）</option></select></label>
<p v-if="editing&&draft.msrp_source==='www'">提交时核验 WWW USD、SKU 和原价，确认发布后更新 MSRP，不使用促销价。</p>
<div class="b2b-product-grid"><label v-for="(label,key) in fields" :key="key">{{label}}<input v-if="editing" v-model="draft[key]" :disabled="key==='msrp'&&draft.msrp_source==='www'" inputmode="decimal"  :aria-label="label"><strong v-else>{{standard.published?.[key]??'—'}}</strong></label><label>Dropshipping Price (USD)<strong>{{editing?(draft.distributor_price&&/^\d+(?:\.\d{1,2})?$/.test(draft.distributor_price)?((Math.round(Number(draft.distributor_price)*100)+Math.round(Number(standard.dropshipping_markup??'8')*100))/100).toFixed(2):'—'):standard.published?.dropshipping_price??'—'}}</strong><small>尾程另计</small></label></div>
<div v-if="editing"><label>规格<textarea v-model="draft.specifications" maxlength="4000" rows="3"/></label><label>特点<textarea v-model="draft.features" maxlength="4000" rows="3"/></label><button class="mvp-button" @click="editing=false" :disabled="busy">取消</button> <button class="mvp-button mvp-button-primary" @click="submit" :disabled="busy">保存并发布价格与参数</button></div>
<div v-else><p>规格：{{standard.published?.specifications||'—'}}</p><p>特点：{{standard.published?.features||'—'}}</p><button v-if="standard.can_edit&&!standard.pending_revision_id" class="mvp-button" @click="edit">编辑 B2B 价格与参数</button></div>
<p v-if="note" role="status">{{note}}</p><p v-if="error" role="alert">{{error}}</p>
</section>
</template>
<style scoped>
.b2b-product-prices{margin-top:22px;border-top:1px solid #dce6e8;padding-top:18px}.b2b-product-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px;margin:12px 0}.b2b-product-prices label{display:flex;flex-direction:column;gap:6px;margin:8px 0}.b2b-product-prices input,.b2b-product-prices textarea{border:1px solid #cbd5e1;border-radius:6px;padding:8px;width:100%;background:transparent;color:inherit}.b2b-product-prices p{white-space:pre-wrap;overflow-wrap:anywhere}
</style>
