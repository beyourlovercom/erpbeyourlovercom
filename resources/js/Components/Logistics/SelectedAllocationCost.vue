<script setup lang="ts">
import {costMoney,costNative,allocationCostReason,allocationCostStatusLabels,type AllocationCost} from '../../lib/allocationCostConfirmation'
withDefaults(defineProps<{quote:AllocationCost|null;loading?:boolean;error?:string;showFactory?:boolean;readonly?:boolean;embedded?:boolean}>(),{showFactory:true})
defineEmits<{refresh:[]}>()
</script>
<template>
  <section class="selected-cost" :class="{embedded}" data-testid="selected-allocation-cost">
    <div class="cost-heading"><strong>{{readonly?'分仓确认费用快照':'当前分仓方案费用'}}</strong><button v-if="!readonly&&!embedded" type="button" :disabled="loading" @click="$emit('refresh')">重新计算</button></div>
    <small v-if="loading" role="status">正在重新计算…</small>
    <small v-else-if="error" role="status">{{error}}；可继续尝试分仓，服务器会核验当前费用。</small>
    <small v-else-if="!quote">选择实际发货仓和商品后自动计算。</small>
    <template v-else>
      <div class="cost-lines">
      <div v-for="(g,i) in quote.groups" :key="i" class="cost-line">
        <span><b>{{String.fromCharCode(65+i)}} · {{g.warehouse_name}}</b><small>{{g.carrier??'待确认物流商'}} {{g.service??''}}<template v-if="g.rate?.version_number"> · 报价 V{{g.rate.version_number}}</template></small><small v-if="g.measurement">{{g.measurement.weight_kg}} kg · {{g.measurement.dimensions_cm?.join(' × ')??'尺寸未知'}}<template v-if="g.measurement.dimensions_cm"> cm</template></small></span>
        <span class="cost-amount"><b>{{costMoney(g.amount_cny)}}</b><small>{{costNative(g.native_totals)}}</small><small>{{allocationCostStatusLabels[g.status]??g.status}}<template v-if="g.reason"> · {{allocationCostReason(g.reason)}}</template><template v-if="readonly&&g.rate?.version_status==='draft'"> · 所选渠道费率尚未审核</template></small></span>
      </div>
      <div class="cost-line" v-if="showFactory!==false"><span>全部中国工厂直发参考</span><b>{{costMoney(quote.factory_default_reference?.amount_cny)}}</b></div>
      <div class="cost-line"><span>{{quote.total_cny!=null?'当前预计合计':'已知费用小计'}}<small v-if="quote.partial_group_count||quote.unknown_group_count">{{quote.partial_group_count}} 组部分估算、{{quote.unknown_group_count}} 组人民币费用未知；不含未知费用。</small></span><b class="cost-total">{{costMoney(quote.total_cny??quote.known_subtotal_cny)}}<template v-if="quote.total_cny==null&&quote.known_subtotal_cny!=null"> + 未知费用</template></b></div>
      </div>
      <small v-if="readonly">{{quote.confirmation_status==='system_estimated'?'系统估算，未人工确认':quote.confirmation_status==='confirmed'?'已确认':quote.confirmation_status==='reviewer_approved_warehouse_edit'?'审核员改仓确认':'费用未完整确认'}} · 北京时间 {{quote.confirmed_at?.replace('T',' ').slice(0,19)}} · 操作账号 ID {{quote.confirmed_by}} · 历史快照，不随新报价变化。</small>
      <small v-else-if="!embedded">预估不代表实际账单或可寄送认证；官网和网红订单按分仓审核规则判断。USPS 仅实重参考价未含体积重和尺寸附加费。</small>
    </template>
  </section>
</template>
<style scoped>
.selected-cost{margin:8px 18px;padding:9px 12px;border:1px solid #dbe3ec;border-radius:7px;font-size:12px;display:grid;gap:6px}
.selected-cost small{display:block;color:#64748b;font-size:11px}
.cost-line{display:flex;gap:12px;justify-content:space-between;align-items:center;padding:5px 0;border-bottom:1px solid #e2e8f0}
.cost-amount{text-align:right}.cost-total{font-size:15px}
.cost-heading{display:flex;justify-content:space-between;align-items:center;gap:8px}
.cost-lines{display:grid;gap:2px}
.selected-cost.embedded{margin:0;padding:0;border:0;border-radius:0;display:flex;align-items:center;flex-wrap:wrap;gap:4px 10px}
.embedded .cost-heading{flex:none}
.embedded .cost-lines{flex:1 1 100%;grid-template-columns:repeat(auto-fit,minmax(min(210px,100%),1fr));gap:4px 12px}
.embedded .cost-line{padding:3px 0;border-bottom:0;gap:6px;align-items:flex-start}
.embedded .cost-line:last-child{font-weight:650}

</style>
