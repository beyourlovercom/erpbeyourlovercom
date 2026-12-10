<script setup lang="ts">
import { computed, watch } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { protectedLifecycle, type ProductTagsDetail } from './productTags'
const props = defineProps<{detail: ProductTagsDetail; canOperate: boolean}>()
const form = useForm({lifecycle_status: props.detail.product.lifecycle_status, supply_type: props.detail.product.supply_type, tag_ids: [...props.detail.product.tag_ids]})
watch(() => props.detail.product, p => { form.defaults({lifecycle_status:p.lifecycle_status,supply_type:p.supply_type,tag_ids:[...p.tag_ids]}); form.reset() })
const visibleTags = computed(() => props.detail.tags.filter(t => t.is_active || form.tag_ids.includes(t.id)))
const stockChoices = ['库存充足','库存预警','缺货','部分仓缺货','补货在途','库存积压']
function toggleTag(id:number) { form.tag_ids = form.tag_ids.includes(id) ? form.tag_ids.filter(x=>x!==id) : [...form.tag_ids,id] }
function save() {
  if (!props.canOperate || form.processing) return
  if (protectedLifecycle(form.lifecycle_status) && form.lifecycle_status !== props.detail.product.lifecycle_status
      && !window.confirm('确认修改生命周期？该状态需要官网 Sold Out 同步，真实库存不会被清零。')) return
  form.patch('/products/'+props.detail.product.id+'/tags', {preserveScroll:true})
}
</script>
<template>
  <article class="erp-form-card product-tag-editor">
    <h3>产品标签</h3>
    <p class="tag-note">生命周期与经营标签独立管理。库存来自现有 ERP 数据。</p>
    <form @submit.prevent="save">
      <fieldset :disabled="!canOperate || form.processing">
        <section><h4>生命周期 · 单选</h4>
          <div class="tag-row">
            <span v-if="form.lifecycle_status===null" class="tag-chip unclassified">未分类</span>
            <button v-for="(label,key) in detail.lifecycles" :key="key" type="button" class="tag-chip" :class="[key,{selected:form.lifecycle_status===key}]" :aria-pressed="form.lifecycle_status===key" @click="form.lifecycle_status=key">{{label}}</button>
          </div>
          <small v-if="form.errors.lifecycle_status" role="alert">{{form.errors.lifecycle_status}}</small>
        </section>
        <section><h4>经营标签 · 多选</h4>
          <div class="tag-row"><button v-for="tag in visibleTags" :key="tag.id" type="button" class="tag-chip" :class="{selected:form.tag_ids.includes(tag.id)}" :style="form.tag_ids.includes(tag.id)?{borderColor:tag.color}:{}" :aria-pressed="form.tag_ids.includes(tag.id)" :disabled="!tag.is_active&&!form.tag_ids.includes(tag.id)" @click="toggleTag(tag.id)">{{tag.name}}{{tag.is_active?'':'（停用）'}}</button></div>
          <small v-if="form.errors.tag_ids" role="alert">{{form.errors.tag_ids}}</small>
        </section>
        <section><h4>供应来源 · 单选</h4>
          <div class="tag-row"><span v-if="form.supply_type===null" class="tag-chip unclassified">未分类</span><button v-for="(label,key) in detail.supplyTypes" :key="key" type="button" class="tag-chip" :class="{selected:form.supply_type===key}" :aria-pressed="form.supply_type===key" @click="form.supply_type=key">{{label}}</button></div>
        </section>
      </fieldset>
      <section><h4>库存状态 · 现有数据自动识别</h4>
        <div class="tag-row"><span v-for="label in stockChoices" :key="label" class="tag-chip stock" :class="{selected:detail.product.stock_labels.includes(label)}">{{label}}</span><span v-for="label in detail.product.stock_labels.filter(x=>!stockChoices.includes(x))" :key="label" class="tag-chip stock">{{label}}</span></div>
        <p class="tag-note">补货在途、库存积压仅在有真实业务依据时显示为已识别状态。</p>
      </section>
      <section class="tag-footer"><span>官网销售状态：{{detail.product.woo_sale_state}} <small v-if="detail.product.woo_checked_at">最近核实：{{detail.product.woo_checked_at}}</small></span><Link v-if="canOperate&&detail.product.woo_sync_status==='failed'" :href="'/products/'+detail.product.id+'/tags/retry-sale-sync'" method="post" as="button" class="mvp-button mvp-button-secondary" preserve-scroll>重试官网同步</Link><button v-if="canOperate" type="submit" class="mvp-button mvp-button-primary" :disabled="form.processing||!form.isDirty">{{form.processing?'保存中…':'保存产品标签'}}</button></section>
      <p v-for="(error,key) in form.errors" :key="key" role="alert" class="tag-error">{{error}}</p>
    </form>
  </article>
</template>
<style scoped>
.product-tag-editor{margin-bottom:16px}
.product-tag-editor h3{margin:0 0 8px}
.product-tag-editor h4{margin:0 0 13px;font-size:14px}
.product-tag-editor fieldset{border:0;padding:0;margin:0;min-width:0}
.product-tag-editor section{padding:18px 0;border-top:1px solid #e6eaed}
.tag-row{display:flex;flex-wrap:wrap;gap:8px}
.tag-chip{font:inherit;font-size:13px;border:1px solid #dee3e6;border-radius:8px;background:#fff;color:#35434a;padding:8px 12px;line-height:1.4}
button.tag-chip{cursor:pointer}
.tag-chip.selected{background:#e2f1ec;border-color:#257b77;color:#17675d;font-weight:650;box-shadow:inset 0 0 0 1px currentColor}
.tag-chip.development,.tag-chip.sampling{background:#edf3fd;color:#2458a6}
.tag-chip.paused,.tag-chip.clearance{background:#fff4d8;color:#8f5a12}
.tag-chip.discontinued{background:#fde7e6;color:#a52a2a}
.tag-chip.obsolete,.tag-chip.unclassified,.tag-chip.stock:not(.selected){background:#f2f4f5;color:#68747b}
.tag-note{font-size:12px;color:#7a878f}
.tag-footer{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.tag-error{color:#a52a2a}
</style>
