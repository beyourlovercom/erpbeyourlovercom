<script setup lang="ts">
import { customsFields, customsRegions, type CustomsValues } from './customsProfile'
defineProps<{ values: CustomsValues; errors: Record<string, string>; prefix: string }>()
</script>
<template>
  <div class="customs-profile-fields">
    <section v-for="region in customsRegions" :key="region.key" class="customs-profile-region">
      <h4>{{ region.label }}申报资料</h4>
      <div class="customs-profile-grid">
        <div v-for="field in customsFields.filter(f => f.region === region.key)" :key="field.key">
          <label :for="prefix + '-' + field.key">{{ field.label }}</label>
          <input :id="prefix + '-' + field.key" v-model="values[field.key]" class="erp-input"
            :type="field.money ? 'number' : 'text'" :step="field.money ? '0.01' : undefined"
            :min="field.money ? '0.01' : undefined" :maxlength="field.key.endsWith('_evidence') ? 500 : 255"
            :aria-invalid="!!errors[field.key]" placeholder="待填写" />
          <p v-if="errors[field.key]" class="erp-field-error">{{ errors[field.key] }}</p>
        </div>
      </div>
    </section>
    <p class="customs-profile-note">独立于销售价格。填写真实品名及符合目的地海关估价规则的参考价值，记录依据；出单前需核对本单价值。</p>
  </div>
</template>
<style scoped>
.customs-profile-fields { margin-top: 16px; }
.customs-profile-region { border-top: 1px solid #e2e8e8; padding-top: 12px; margin-top: 12px; }
.customs-profile-region h4 { font-size: 14px; margin: 0 0 12px; }
.customs-profile-grid { display:grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 12px 16px; }
.customs-profile-grid label { display:block; font-size: 13px; margin-bottom: 5px; }
.customs-profile-grid input { width:100%; min-width:0; }
.customs-profile-note { color:#65756f; font-size:12px; margin-top:12px; }
@media(max-width:760px){.customs-profile-grid{grid-template-columns:1fr}}
</style>
