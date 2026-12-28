<script setup lang="ts">
import { Link } from '@inertiajs/vue3'

import type { LegacyRow } from '../../lib/legacyArchive'
defineProps<{rows:LegacyRow[]; compact?:boolean}>()
const labels:Record<string,string> = {
  exact_order_tracking:'订单+运单一致', order_only_review:'仅订单匹配 · 待审核',
  tracking_only_review:'仅运单匹配 · 待审核', unmatched:'未匹配 · 历史档案',
  identity_conflict:'身份冲突 · 待审核', missing_tracking:'缺运单号',
  missing_order:'缺订单号', missing_order_and_tracking:'缺订单与运单号 · 待审核', tracking_requires_review:'非标准运单 · 待审核', source_variant_review:'补充分歧证据 · 待审核',
}
</script>
<template>
  <div class="mvp-table-wrap">
    <table class="mvp-table legacy-archive-table">
      <thead><tr><th>历史订单编号</th><th>历史物流单号</th><th>已核实 ERP 订单</th><th>网红档案</th><th>原状态</th><th>仓库</th><th v-if="!compact">承运商</th><th>SKU</th><th v-if="!compact">数量</th><th v-if="!compact">原录入时间</th><th>关联状态</th><th v-if="!compact">来源</th></tr></thead>
      <tbody>
        <tr v-for="r in rows" :key="r.id">
          <td>{{ r.source_order_no || '—' }}</td><td class="legacy-tracking">{{ r.source_tracking_raw || '—' }}</td>
          <td><Link v-if="r.order_url" :href="r.order_url" class="mvp-link">{{r.order_number}}</Link><span v-else>—</span></td>
          <td><Link v-if="r.kol_url" :href="r.kol_url" class="mvp-link">{{r.kol_name}}</Link><span v-else>—</span><small v-if="r.kol_match_kind==='identity_conflict'" class="legacy-review">网红身份冲突 · 待审核</small></td>
          <td>{{r.source_status_raw || '—'}}</td><td>{{r.source_warehouse_raw || '—'}}</td><td v-if="!compact">{{r.source_carrier_raw || '—'}}</td>
          <td>{{r.source_sku_raw || '—'}}</td><td v-if="!compact">{{r.source_quantity_raw || '—'}}</td><td v-if="!compact">{{r.source_input_time_raw || '—'}}</td>
          <td><span>{{labels[r.match_kind] || r.match_kind}}</span><small v-if="r.duplicate_evidence" class="legacy-review">重复证据（已保留来源）</small></td>
          <td v-if="!compact"><small>{{r.filename}} · 第 {{r.source_row_number}} 行</small></td>
        </tr>
        <tr v-if="!rows.length"><td :colspan="compact?8:12" class="mvp-empty">没有符合条件的历史档案。</td></tr>
      </tbody>
    </table>
  </div>
</template>
<style scoped>
.legacy-archive-table{font-size:13px}.legacy-archive-table td{vertical-align:top;max-width:240px;overflow-wrap:anywhere}.legacy-tracking{white-space:pre-wrap;min-width:160px}.legacy-review{display:block;color:#966d1d;margin-top:3px}
</style>
