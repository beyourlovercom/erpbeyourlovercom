<script setup lang="ts">
import {ref} from 'vue'
import axios from 'axios'
import {router} from '@inertiajs/vue3'
const props=defineProps<{product:Record<string,any>;standard:{revision_id:number|null;published:Record<string,any>|null;pending:Record<string,any>|null;pending_revision_id:number|null;can_edit:boolean;reviewed_at:string|null}}>()
const editing=ref(false),busy=ref(false),error=ref(''),note=ref('')
const fields={msrp:'MSRP (USD)',wholesale_price:'Wholesale Price (USD)',distributor_price:'Distributor Price (USD)'} as const
const draft=ref({msrp:'',wholesale_price:'',distributor_price:'',specifications:'',features:''})
function edit(){const row=props.standard.published;draft.value={msrp:String(row?.msrp??''),wholesale_price:String(row?.wholesale_price??''),distributor_price:String(row?.distributor_price??''),specifications:row?.specifications??'',features:row?.features??''};editing.value=true;error.value='';note.value=''}
async function submit(){busy.value=true;error.value='';try{await axios.post('/b2b/data/product/'+props.product.id+'/submit',{base_revision_id:props.standard.revision_id,...draft.value});editing.value=false;note.value='已提交标准价表审核，原报价不变。';router.reload({only:['b2bStandard']})}catch(e:any){error.value=e.response?.data?.message??'提交失败'}finally{busy.value=false}}
</script>
<template>
<section class="b2b-product-prices">
<h3>WWW 官网价格</h3><p>Regular Price：{{product.regular_price??'—'}} · Sale Price：{{product.sale_price??'—'}}</p>
<h3>B2B 标准价格与商务参数</h3><p>与 B2B 标准价表使用同一已审核版本，不重复保存价格。V{{standard.revision_id??'—'}} · {{standard.reviewed_at??'尚未发布'}}</p>
<div v-if="standard.pending_revision_id">标准价表已有待审核版本 V{{standard.pending_revision_id}}，审核后方可继续修改。</div>
<div class="b2b-product-grid"><label v-for="(label,key) in fields" :key="key">{{label}}<input v-if="editing" v-model="draft[key]" inputmode="decimal" :aria-label="label"><strong v-else>{{standard.published?.[key]??'—'}}</strong></label></div>
<div v-if="editing"><label>规格<textarea v-model="draft.specifications" maxlength="4000" rows="3"/></label><label>特点<textarea v-model="draft.features" maxlength="4000" rows="3"/></label><button class="mvp-button" @click="editing=false" :disabled="busy">取消</button> <button class="mvp-button mvp-button-primary" @click="submit" :disabled="busy">提交价格与参数审核</button></div>
<div v-else><p>规格：{{standard.published?.specifications||'—'}}</p><p>特点：{{standard.published?.features||'—'}}</p><button v-if="standard.can_edit&&!standard.pending_revision_id" class="mvp-button" @click="edit">编辑 B2B 价格与参数</button></div>
<p v-if="note" role="status">{{note}}</p><p v-if="error" role="alert">{{error}}</p>
</section>
</template>
<style scoped>
.b2b-product-prices{margin-top:22px;border-top:1px solid #dce6e8;padding-top:18px}.b2b-product-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin:12px 0}.b2b-product-prices label{display:flex;flex-direction:column;gap:6px;margin:8px 0}.b2b-product-prices input,.b2b-product-prices textarea{border:1px solid #cbd5e1;border-radius:6px;padding:8px;width:100%;background:transparent;color:inherit}.b2b-product-prices p{white-space:pre-wrap;overflow-wrap:anywhere}
</style>
