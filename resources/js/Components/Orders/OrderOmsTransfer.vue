<script setup lang="ts">
import { orderCountryLabel } from '../../lib/countryStandard'
import { computed, ref } from 'vue'
import axios from 'axios'
import { router } from '@inertiajs/vue3'

type PreviewRow = { row: number; order_number: string; customer: string; country: string; sku_detail: string; total_quantity: number; email?: string | null; owner?: string; unit_price?: string }
type Problem = { row: number; message: string }
type Preview = { count: number; row_count: number; valid_count: number; errors: Problem[]; preview: PreviewRow[]; token: string | null }
const props = defineProps<{ exportUrl: string; canImport: boolean; canConfirmImport?: boolean; canAmazon?: boolean; defaultPartnerId?: string; defaultPartnerCode?: string; canExport: boolean; total: number; selectedOrderIds: number[] }>()
const emit = defineEmits<{ (event: 'clear-selection'): void }>()
const selectedCount = computed(() => props.selectedOrderIds.length)
const selectionMode = computed(() => selectedCount.value > 0)
const activeExportUrl = computed(() => selectionMode.value
  ? '/orders/oms/export?selected_order_ids=' + props.selectedOrderIds.join(',')
  : props.exportUrl)
const csvUrl = computed(() => activeExportUrl.value + (activeExportUrl.value.includes('?') ? '&' : '?') + 'format=csv')
const open = ref(false)
const busy = ref(false)
const file = ref<File | null>(null)
const importType = ref('')
const sourceFormat = ref('standard')
type AmazonMapping = { source_sku: string; erp_sku: string; unit_price: string; currency: string }
const amazonMapping = ref<AmazonMapping[]>([])
const amazonMode = computed(() => props.canAmazon === true && importType.value === 'collaboration' && sourceFormat.value === 'amazon_fbm')
const mappingReady = computed(() => !amazonMode.value || (amazonMapping.value.length > 0 && amazonMapping.value.every(m => m.erp_sku.trim() && /^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/.test(m.unit_price) && /^[A-Z]{3}$/.test(m.currency))))
function appendAmazon(payload: FormData) {
  if (amazonMode.value) {
    payload.append('source_format', 'amazon_fbm')
    payload.append('amazon_mapping', JSON.stringify(amazonMapping.value))
  }
}
function changeAmazonMapping() { preview.value = null; committed.value = null; message.value = '' }
function resetAmazonMapping() { amazonMapping.value = []; changeAmazonMapping() }
function changeFormat() { file.value = null; resetAmazonMapping(); const input = document.getElementById('oms-grid-import-file') as HTMLInputElement | null; if (input) input.value = '' }
async function readAmazon() {
  if (!amazonMode.value || !file.value || !partnerReady.value || busy.value || partnerBusy.value) return
  resetAmazonMapping()
  busy.value = true
  const payload = new FormData()
  payload.append('file', file.value)
  payload.append('partner_id', partnerId.value)
  try {
    const { data } = await axios.post<{ mapping: AmazonMapping[]; order_count: number }>('/orders/oms/import/amazon-fields', payload)
    amazonMapping.value = data.mapping
    message.value = '已读取 ' + data.order_count + ' 单，请核对 SKU 并填写合作结算价和币种。'
  } catch (error) { message.value = errorMessage(error) }
  finally { busy.value = false }
}
type Partner = { id: number; code: string; name: string; identity_prefix: string | null; is_active: boolean }
const partners = ref<Partner[]>([])
const partnerId = ref('')
const canManagePartners = ref(false)
const showAddPartner = ref(false)
const newPartnerName = ref('')
const newPartnerPrefix = ref('')
const editingPartnerId = ref<number | null>(null)
const prefixValid = computed(() => /^[A-Z]{2,8}$/.test(newPartnerPrefix.value.trim().toUpperCase()))
const partnerBusy = ref(false)
const isCollaboration = computed(() => importType.value === 'collaboration')
const partnerReady = computed(() => !isCollaboration.value || (partnerId.value !== '' && partners.value.some(p => String(p.id) === partnerId.value && !!p.identity_prefix)))
const partnerName = computed(() => partners.value.find(p => String(p.id) === partnerId.value)?.name ?? '未指定')
const typeLabels: Record<string, string> = { website: '网站订单', kol: '网红订单', manual_other: '外采订单', collaboration: '合作订单' }
const changeImportType = () => { partnerId.value = ''; if (sourceFormat.value !== 'standard') { sourceFormat.value = 'standard'; changeFormat() } else resetAmazonMapping() }
const changePartner = resetAmazonMapping
const preview = ref<Preview | null>(null)
const message = ref('')
const committed = ref<{ created: number; orders: Array<{ id: number; erp_order_id: string }> } | null>(null)
const canConfirm = computed(() => props.canConfirmImport === true && !!importType.value && partnerReady.value && file.value !== null && mappingReady.value && preview.value?.errors.length === 0 && !!preview.value?.token && !busy.value && !partnerBusy.value)
const close = () => { if (busy.value || partnerBusy.value) return; open.value = false }
const chooseFile = (event: Event) => {
  file.value = (event.target as HTMLInputElement).files?.[0] ?? null
  amazonMapping.value = []
  preview.value = null
  committed.value = null
  message.value = ''
}
const errorMessage = (error: unknown): string => {
  if (axios.isAxiosError(error)) {
    const response = error.response?.data as { errors?: Record<string, string[]>; message?: string } | undefined
    const first = response?.errors ? Object.values(response.errors).flat()[0] : null
    return String(first ?? response?.message ?? '请求失败，请检查网络及权限')
  }
  return '请求失败，请检查文件内容'
}
async function loadPartners() {
  try {
    const { data } = await axios.get<{ partners: Partner[]; can_manage: boolean }>('/orders/collaboration/partners')
    partners.value = data.partners
    canManagePartners.value = data.can_manage
  } catch (error) { message.value = errorMessage(error) }
}
async function openDialog() {
  open.value = true
  await loadPartners()
  if (props.defaultPartnerId && partners.value.some(p => String(p.id) === props.defaultPartnerId)) {
    importType.value = 'collaboration'
    partnerId.value = props.defaultPartnerId
    sourceFormat.value = props.canAmazon && props.defaultPartnerCode === 'AMAZON_JENNY' ? 'amazon_fbm' : 'standard'
    changeFormat()
  }
}
function editPartner(partner?: Partner) {
  editingPartnerId.value = partner?.id ?? null
  newPartnerName.value = partner?.name ?? ''
  newPartnerPrefix.value = partner?.identity_prefix ?? ''
  showAddPartner.value = true
}
async function createPartner() {
  const name = newPartnerName.value.trim()
  if (!name || !prefixValid.value || busy.value || partnerBusy.value || !canManagePartners.value) return
  partnerBusy.value = true
  try {
    const payload = { name, identity_prefix: newPartnerPrefix.value.trim().toUpperCase() }
    const editing = editingPartnerId.value
    const { data } = editing === null
      ? await axios.post<{ partner: Partner }>('/orders/collaboration/partners', payload)
      : await axios.patch<{ partner: Partner }>('/orders/collaboration/partners/' + editing, payload)
    partners.value = [...partners.value.filter(p => p.id !== data.partner.id), data.partner].sort((a, b) => a.name.localeCompare(b.name, 'zh-CN'))
    partnerId.value = String(data.partner.id)
    amazonMapping.value = []
    newPartnerName.value = ''
    newPartnerPrefix.value = ''
    editingPartnerId.value = null
    showAddPartner.value = false
    preview.value = null
    committed.value = null
    message.value = '已保存合作商：' + data.partner.name + '。请重新预检。'
  } catch (error) { message.value = errorMessage(error) }
  finally { partnerBusy.value = false }
}
async function inspect() {
  if (!file.value || !importType.value || !partnerReady.value || !mappingReady.value || busy.value || partnerBusy.value) return
  busy.value = true
  preview.value = null
  message.value = ''
  const payload = new FormData()
  payload.append('file', file.value)
  payload.append('import_type', importType.value)
  if (isCollaboration.value) payload.append('partner_id', partnerId.value)
  appendAmazon(payload)
  try {
    const { data } = await axios.post<Preview>('/orders/oms/import/preview', payload)
    preview.value = data
    message.value = data.errors.length
      ? '预检发现 ' + data.errors.length + ' 项问题，请核对文件和映射后重新预检。'
      : '预检通过：' + data.count + ' 个' + (isCollaboration.value ? partnerName.value + ' · ' : '') + typeLabels[importType.value] + '、共 ' + data.row_count + ' 个 SKU 行；不会修改现有订单。'
  } catch (error) { message.value = errorMessage(error) }
  finally { busy.value = false }
}
async function confirm() {
  if (!canConfirm.value || !file.value || !preview.value?.token) return
  if (!window.confirm('确定批量创建 ' + preview.value.count + ' 个真实 ERP ' + (isCollaboration.value ? partnerName.value + ' · ' : '') + typeLabels[importType.value] + '吗？该操作会产生订单编号及审计记录，无法通过取消导入直接撤销。')) return
  busy.value = true
  message.value = ''
  const payload = new FormData()
  payload.append('file', file.value)
  payload.append('token', preview.value.token)
  payload.append('import_type', importType.value)
  if (isCollaboration.value) payload.append('partner_id', partnerId.value)
  appendAmazon(payload)
  payload.append('confirm', '1')
  try {
    const { data } = await axios.post<{ created: number; orders: Array<{ id: number; erp_order_id: string }> }>('/orders/oms/import/confirm', payload)
    committed.value = data
    preview.value = null
    file.value = null
    message.value = '批量创建完成：' + data.created + ' 个订单。'
    router.reload({ only: ['orders'] })
  } catch (error) {
    message.value = errorMessage(error) + '。请重新上传并预检，确认之前不会继续创建。'
    preview.value = null
  } finally { busy.value = false }
}
</script>

<template>
  <div class="oms-transfer-actions">
    <button v-if="canImport" type="button" @click="openDialog">导入</button>
    <span v-if="canExport && selectionMode" class="oms-export-scope" title="导出所选订单的全部 SKU 行，不再使用当前筛选条件">已选 {{ selectedCount }} 单</span>
    <a v-if="canExport && selectedCount <= 200 && (selectionMode || total <= 2000)" :href="activeExportUrl" class="oms-transfer-export">导出{{ selectionMode ? '已选 ' + selectedCount + ' 单' : '筛选结果' }} XLSX</a>
    <span v-else-if="canExport" class="oms-export-limit">XLSX {{ selectedCount > 200 ? '选择上限200单' : '请筛选到≤2000单' }}</span>
    <a v-if="canExport && selectedCount <= 200" :href="csvUrl" class="oms-transfer-export">导出{{ selectionMode ? '已选 ' + selectedCount + ' 单' : '筛选结果' }} CSV</a>
    <button v-if="selectionMode" type="button" aria-label="清除已选订单" @click="emit('clear-selection')">清除选择</button>
  </div>
  <Teleport to="body">
    <div v-if="open" class="oms-import-overlay" role="presentation" @click.self="close">
      <section class="oms-import-dialog" role="dialog" aria-modal="true" aria-label="导入订单" tabindex="-1">
        <header class="oms-import-head">
          <strong>批量导入订单</strong>
          <button type="button" aria-label="关闭导入弹窗" :disabled="busy" @click="close">×</button>
        </header>
        <main class="oms-import-body">
          <div class="oms-template-panel">
            <label for="oms-import-type"><strong>订单类型</strong></label>
            <select id="oms-import-type" v-model="importType" :disabled="busy || partnerBusy" @change="changeImportType">
              <option value="" disabled>请选择订单类型</option>
              <option value="website">网站订单</option>
              <option value="kol">网红订单</option>
              <option value="manual_other">外采订单</option>
              <option value="collaboration">合作订单</option>
            </select>
            <div v-if="isCollaboration" class="oms-partner-choice">
              <label for="oms-import-partner"><strong>所属合作商 *</strong></label>
              <select id="oms-import-partner" v-model="partnerId" :disabled="busy || partnerBusy" @change="changePartner">
                <option value="" disabled>请选择合作商</option>
                <option v-for="partner in partners" :key="partner.id" :value="String(partner.id)">{{ partner.name }}（{{ partner.identity_prefix ?? '未设置缩写' }}）</option>
              </select>
              <div v-if="canManagePartners" class="oms-partner-management">
                <strong>合作商管理</strong>
                <table class="oms-preview-table">
                  <thead><tr><th>合作商名称</th><th>编号缩写</th><th>状态</th><th>操作</th></tr></thead>
                  <tbody><tr v-for="partner in partners" :key="partner.id"><td>{{ partner.name }}</td><td>{{ partner.identity_prefix ?? '未设置' }}</td><td>启用</td><td><button type="button" class="oms-partner-add-trigger" :disabled="busy || partnerBusy" @click="editPartner(partner)">编辑</button></td></tr></tbody>
                </table>
                <button type="button" class="oms-partner-add-trigger" :disabled="busy || partnerBusy" @click="editPartner()">＋ 新增合作商</button>
                <form v-if="showAddPartner" class="oms-partner-add" @submit.prevent="createPartner">
                  <strong>{{ editingPartnerId === null ? '新增合作商' : '编辑合作商' }}</strong>
                  <label for="oms-partner-new-name">合作商名称</label>
                  <input id="oms-partner-new-name" v-model="newPartnerName" maxlength="160" placeholder="如：亚马逊 Jenny" :disabled="partnerBusy || busy" />
                  <label for="oms-partner-prefix">订单编号缩写 *</label>
                  <input id="oms-partner-prefix" v-model="newPartnerPrefix" maxlength="8" placeholder="如：CY" :disabled="partnerBusy || busy" class="oms-prefix-input" />
                  <small>2–8 位英文字母，自动转为大写；修改仅影响新订单。</small>
                  <small v-if="prefixValid">编号示例：<strong>{{ newPartnerPrefix.trim().toUpperCase() }}27552-007</strong></small>
                  <div class="oms-partner-buttons"><button type="submit" :disabled="!newPartnerName.trim() || !prefixValid || partnerBusy || busy">{{ partnerBusy ? '保存中…' : '保存合作商' }}</button><button type="button" :disabled="partnerBusy" @click="showAddPartner = false">取消</button></div>
                </form>
              </div>
              <small>归属写入 ERP 订单，分仓和物流变更不会影响合作商身份。</small>
            </div>
            <template v-if="canAmazon && isCollaboration">
              <label for="oms-source-format"><strong>文件格式</strong></label>
              <select id="oms-source-format" v-model="sourceFormat" :disabled="busy || partnerBusy" @change="changeFormat">
                <option value="standard">ERP 标准模板 XLSX</option><option value="amazon_fbm">Amazon FBM 待发货报表（开发版）</option>
              </select>
            </template>
            <strong>{{ amazonMode ? 'Amazon 原始待发货报表' : '模板 2 · 一行一个 SKU' }}</strong>
            <p v-if="amazonMode">上传原始 TXT、TSV、CSV 或 XLSX，无需调整列名或顺序，兼容官方可选字段。以待发货数量为准；合作结算价格需人工确认，不使用 Amazon 零售价。空白模板仅用于字段参考，优先上传 Seller Central 原始报表。</p>
            <p v-if="importType === 'kol'">email 填写收件邮箱；owner 填写网红负责人姓名或登录邮箱，留空归当前上传人。免费样品单价可填写 0 或留空。</p>
            <p v-if="!amazonMode">同一个来源订单号的多行 SKU 归为一张订单；首行填写收件信息，后续行重复订单号、SKU、数量、单价即可。黄色表头为必填。XLSX 最多 200 单、2000 个 SKU 行。</p>
            <div class="oms-import-file">
              <label class="oms-file-button" for="oms-grid-import-file">选择文件</label>
              <input id="oms-grid-import-file" type="file" :accept="amazonMode ? '.txt,.tsv,.csv,.xlsx' : '.xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'" :disabled="busy" @change="chooseFile" />
              <a v-if="!amazonMode" href="/orders/oms/import/template" class="oms-template-link">下载导入模板 XLSX</a>
              <a v-else href="/orders/oms/import/template?source_format=amazon_fbm" class="oms-template-link">下载 Amazon 导入模板 TXT</a>
            </div>
            <small v-if="file">{{ file.name }} · {{ Math.ceil(file.size / 1024) }} KB</small>
            <template v-if="amazonMode">
              <button type="button" :disabled="busy || partnerBusy || !file || !partnerReady" @click="readAmazon">读取 Amazon SKU</button>
              <div v-if="amazonMapping.length" class="oms-preview-table-wrap">
                <table class="oms-preview-table">
                  <thead><tr><th>Amazon SKU</th><th>ERP SKU</th><th>合作单价</th><th>币种</th></tr></thead>
                  <tbody><tr v-for="m in amazonMapping" :key="m.source_sku"><td>{{ m.source_sku }}</td>
                    <td><input v-model.trim="m.erp_sku" :aria-label="'ERP SKU '+m.source_sku" :disabled="busy" @input="changeAmazonMapping"></td>
                    <td><input v-model.trim="m.unit_price" :aria-label="'结算单价 '+m.source_sku" inputmode="decimal" placeholder="必填" :disabled="busy" @input="changeAmazonMapping"></td>
                    <td><input v-model.trim="m.currency" :aria-label="'币种 '+m.source_sku" maxlength="3" placeholder="USD" :disabled="busy" @input="changeAmazonMapping"></td></tr></tbody>
                </table>
              </div>
            </template>
          </div>
          <p class="oms-import-disclaimer">上传后先预检：SKU 是否存在、商品数量、价格、地址、重复来源订单号均由 ERP 校验。<strong>预检不会创建订单。</strong></p>
          <div v-if="message" role="status" class="oms-import-status">{{ message }}</div>
          <div v-if="preview" class="oms-import-results">
            <strong>预检：共 {{ preview.count }} 单 / {{ preview.row_count }} 个 SKU 行 · 通过 {{ preview.valid_count }} 单 · 错误 {{ preview.errors.length }} 项</strong>
            <ul v-if="preview.errors.length" class="oms-import-errors">
              <li v-for="(issue, i) in preview.errors.slice(0, 40)" :key="i">第 {{ issue.row }} 行：{{ issue.message }}</li>
            </ul>
            <div v-else class="oms-preview-table-wrap">
              <table class="oms-preview-table">
                <thead><tr><th>Excel 行</th><th>来源订单号</th><th>收件人</th><th>国家</th><th>SKU×数量</th><th>件数</th><th v-if="importType === 'kol'">Email</th><th v-if="importType === 'kol'">负责人</th><th v-if="importType === 'kol'">单价</th></tr></thead>
                <tbody><tr v-for="row in preview.preview.slice(0, 100)" :key="row.row"><td>{{ row.row }}</td><td>{{ row.order_number }}</td><td>{{ row.customer }}</td><td>{{ orderCountryLabel(row.country) }}</td><td>{{ row.sku_detail }}</td><td>{{ row.total_quantity }}</td><td v-if="importType === 'kol'">{{ row.email }}</td><td v-if="importType === 'kol'">{{ row.owner }}</td><td v-if="importType === 'kol'">{{ row.unit_price }}</td></tr></tbody>
              </table>
              <small v-if="preview.row_count > 100">页面仅预览前 100 个商品行；服务器已校验全部 {{ preview.row_count }} 行。</small>
            </div>
          </div>
          <div v-if="committed" class="oms-import-finished">
            <strong>已创建 {{ committed.created }} 个订单</strong>
            <p>首个 ERP 订单号：{{ committed.orders[0]?.erp_order_id ?? '—' }}</p>
          </div>
        </main>
        <footer class="oms-import-footer">
          <button type="button" :disabled="busy" @click="close">关闭</button>
          <button type="button" :disabled="!file || !importType || !partnerReady || !mappingReady || busy || partnerBusy" @click="inspect">{{ busy ? '处理中...' : '上传并预检' }}</button>
          <span v-if="!canConfirmImport" class="oms-import-readonly" role="status">预检模式：创建订单未开放</span>
          <button v-else type="button" class="oms-import-commit" :disabled="!canConfirm" @click="confirm">确认创建 {{ preview?.count ?? 0 }} 单</button>
        </footer>
      </section>
    </div>
  </Teleport>
</template>
<style scoped>
.oms-transfer-actions{display:flex;align-items:center;gap:7px;font-size:12px}
.oms-transfer-actions button,.oms-transfer-export{display:inline-flex;align-items:center;text-decoration:none;padding:6px 12px;border:1px solid #cbd5e1;background:#fff;color:#334155;border-radius:5px;font-size:12px;cursor:pointer}
.oms-transfer-actions button:hover,.oms-transfer-export:hover{background:#eff6ff;color:#1d4ed8}
.oms-export-limit{font-size:11px;color:#64748b;white-space:nowrap}
.oms-import-overlay{position:fixed;inset:0;z-index:10500;background:#0f172a99;display:flex;align-items:center;justify-content:center;padding:20px}
.oms-import-dialog{background:white;border-radius:10px;box-shadow:0 12px 45px #0004;width:min(900px,95vw);max-height:90vh;display:flex;flex-direction:column;color:#1f2937}
.oms-import-head{display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #e5e7eb;padding:16px 24px;font-size:19px}
.oms-import-head button{font-size:25px;color:#64748b;border:0;background:transparent;cursor:pointer}
.oms-import-body{padding:24px;overflow:auto;display:flex;flex-direction:column;gap:14px;font-size:13px}
.oms-template-panel{border:1px solid #dbe0e8;border-radius:6px;padding:20px;max-width:640px;display:flex;flex-direction:column;gap:10px}
.oms-template-panel select{max-width:220px;padding:8px;border:1px solid #cbd5e1;border-radius:5px;background:#fff;color:#334155}
.oms-partner-choice{display:flex;align-items:flex-start;flex-direction:column;gap:7px;padding:10px 12px;border:1px solid #bae6d4;border-radius:8px;background:#f0fdf8}
.oms-template-panel .oms-partner-choice strong{font-size:13px}.oms-partner-choice select{min-width:220px}
.oms-partner-add-trigger{border:0;background:transparent;color:#087d67;cursor:pointer;font-size:12px;padding:2px 0}
.oms-partner-management{width:100%;display:flex;flex-direction:column;gap:8px;align-items:stretch}.oms-partner-management .oms-partner-add-trigger{align-self:flex-start}.oms-partner-add{display:flex;flex-direction:column;align-items:flex-start;gap:7px}.oms-prefix-input{text-transform:uppercase}.oms-partner-buttons{display:flex;gap:8px}.oms-partner-add button:disabled{opacity:.5;cursor:not-allowed}.oms-partner-add label{font-size:12px}
.oms-partner-add input{padding:8px;border:1px solid #cbd5e1;border-radius:6px}.oms-partner-add button{padding:8px;border:1px solid #a4dccd;border-radius:6px;background:#e2f5f0;cursor:pointer}
.oms-template-panel strong{font-size:17px}.oms-template-panel p{color:#64748b;font-size:12px;line-height:1.6;margin:0}
.oms-import-file{display:flex;gap:18px;align-items:center;flex-wrap:wrap}
.oms-file-button{cursor:pointer;background:#2252f5;color:#fff;padding:9px 16px;border-radius:5px}
.oms-import-file input{position:absolute;width:1px;height:1px;opacity:0}
.oms-template-link{color:#155dfb;text-decoration:none;font-weight:600}
.oms-import-disclaimer{color:#64748b;margin:0}.oms-import-status{background:#f1f5f9;padding:10px;border-radius:5px}
.oms-import-errors{max-height:140px;overflow:auto;color:#b42318;margin:6px 0}
.oms-preview-table-wrap{max-height:230px;overflow:auto;border:1px solid #e2e8f0}
.oms-preview-table{border-collapse:collapse;width:100%;font-size:12px}
.oms-preview-table th,.oms-preview-table td{white-space:nowrap;text-align:left;padding:6px 8px;border-bottom:1px solid #e2e8f0}
.oms-preview-table th{position:sticky;top:0;background:#f1f5f9}
.oms-import-finished{background:#ecfdf5;padding:10px;border-radius:5px}
.oms-import-footer{display:flex;justify-content:flex-end;gap:8px;border-top:1px solid #e5e7eb;padding:12px 24px}
.oms-import-footer button{padding:8px 14px;background:#fff;border:1px solid #cbd5e1;border-radius:5px;cursor:pointer}
.oms-import-footer button:disabled{opacity:.5;cursor:not-allowed}
.oms-import-readonly{font-size:12px;color:#64748b;align-self:center}
.oms-import-footer .oms-import-commit{background:#155dfb;color:#fff;border-color:#155dfb}
</style>
