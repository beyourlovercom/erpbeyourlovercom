<script setup lang="ts">
// Floating controls submit server query intents; this parent exists only to
// satisfy AG Grid's floating filter contract. No client-side row filtering.
defineExpose({
  isFilterActive: () => false,
  doesFilterPass: () => true,
  getModel: () => null,
  setModel: () => undefined,
})
</script>
<template><span>请使用列筛选框查询全部记录</span></template>
