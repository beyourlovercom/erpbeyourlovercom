<script setup lang="ts">
export type TrackingParcel={order_id:number;label:string;tracking_number:string;status:string;updated_at:string|null;description:string|null;days:number|null;source:string|null;events:{time:string;description:string;location:string}[]}
defineProps<{parcels:TrackingParcel[]}>()
</script>
<template>
 <section v-if="parcels.length" class="tracking-timeline" aria-label="物流运输进度">
  <h3>物流运输进度</h3>
  <div v-for="parcel in parcels" :key="parcel.order_id" class="tracking-parcel">
   <div class="tracking-summary"><strong>{{ parcel.label }} · {{ parcel.tracking_number }}</strong><span :class="['tracking-status',{'delivered':parcel.status==='已签收','exception':parcel.status==='运输异常'}]">{{ parcel.status }}</span></div>
   <small v-if="parcel.source">{{ parcel.source }} · {{ parcel.updated_at ?? '—' }}<template v-if="parcel.days!==null"> · 运输 {{ parcel.days }} 天</template>（物流商时间）</small>
   <p v-if="parcel.description">{{ parcel.description }}</p>
   <details v-if="parcel.events.length"><summary>查看历史轨迹（{{ parcel.events.length }} 条）</summary>
    <ol><li v-for="(event,index) in parcel.events" :key="index"><strong>{{ event.description }}</strong><small>{{ event.time }}<template v-if="event.location"> · {{ event.location }}</template></small></li></ol>
   </details>
   <small v-else>暂无可展示的历史轨迹，请使用上方物流查询链接。</small>
  </div>
  <small>物流证据独立于订单及发货状态，不代表官网同步或财务确认。</small>
 </section>
</template>
<style scoped>
.tracking-timeline{margin-top:12px;display:grid;gap:8px;font-size:13px}.tracking-timeline h3{margin:0;font-size:14px}.tracking-parcel{border:1px solid #e5e7eb;border-radius:6px;padding:10px;display:grid;gap:5px;min-width:0}.tracking-summary{display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px;overflow-wrap:anywhere}.tracking-status{color:#2563eb}.tracking-status.delivered{color:#15803d}.tracking-status.exception{color:#b91c1c}.tracking-timeline small{color:#64748b;display:block}.tracking-timeline p{margin:0;overflow-wrap:anywhere}.tracking-timeline summary{cursor:pointer;color:#2563eb}.tracking-timeline ol{margin:8px 0 0;padding-left:22px;display:grid;gap:8px}.tracking-timeline li{overflow-wrap:anywhere}
</style>
