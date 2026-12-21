<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import axios from 'axios'
import { computed, onBeforeUnmount, onDeactivated, onMounted, ref } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import './ExmailDirectory.css'
import MailSignatureSettings from './components/MailSignatureSettings.vue'

type Grant = { actor: string; read: boolean; send: boolean; manage: boolean }
type Mailbox = { id: string; address: string; kind: string; enabled: boolean; read: boolean; send: boolean; manage: boolean; default: boolean; workspace?: boolean; sync_days: number; auth_state?: string | null; auth_imap?: boolean; auth_smtp?: boolean; grants?: Grant[] }
type Employee = { id: number; name: string }
const props = defineProps<{ canAdmin: boolean; workspace?: boolean; settingsLocked?: boolean; sharedActions?: boolean; supportIndex?: boolean; supportEnrollment?: boolean }>()
const rows = ref<Mailbox[]>([])
const shared = ref<Mailbox[]>([])
const employees = ref<Employee[]>([])
const online = ref(false)
const admin = ref(false)
const busy = ref(false)
const feedback = ref('')
const error = ref(false)
const modal = ref<'create' | 'edit' | 'grant' | null>(null)
const selected = ref<Mailbox | null>(null)
const pairMailbox = ref('')
const address = ref('')
const credential = ref('')
const kind = ref('personal')
const days = ref(30)
const confirmAll = ref(false)
const employee = ref<number | null>(null)
const permission = ref({ read: false, send: false, manage: false })
const base = '/account/mailboxes'
const defaultRows = computed(() => rows.value.filter(m => m.send && m.enabled))
const knownSources = [
    { name: 'Andy', address: 'andy@beyourlover.com' },
    { name: 'Hiko', address: 'hiko@beyourlover.com' },
    { name: 'PR', address: 'pr@beyourlover.com' },
    { name: 'Support', address: 'support@beyourlover.com' },
    { name: 'Newsletter', address: 'newsletter@beyourlover.com' },
]
type Source = { name: string; address: string; mailbox: Mailbox | null }
const sourceRows = computed<Source[]>(() => {
    const actual = new Map([...rows.value, ...shared.value].map(mailbox => [mailbox.address.toLowerCase(), mailbox]))
    const known = props.canAdmin ? knownSources : []
    const result: Source[] = known.map(source => ({ ...source, mailbox: actual.get(source.address) ?? null }))
    for (const source of known) actual.delete(source.address)
    for (const mailbox of actual.values()) result.push({ name: kindLabel(mailbox.kind), address: mailbox.address, mailbox })
    return result
})
const chosenPair = computed(() => shared.value.find(mailbox => mailbox.id === pairMailbox.value))
const pairs = computed(() => shared.value.flatMap(mailbox => (mailbox.grants ?? []).map(grant => ({ mailbox, grant }))))

const scopeLabel = (days: number) => days === 0 ? '全部（需确认）' : days === 365 ? '最近一年' : '最近' + days + '天'
const kindLabel = (type: string) => (({ personal: '个人工作邮箱', shared: '部门共享邮箱', public: '公司公共邮箱' } as Record<string,string>)[type] ?? type)
const connectionLabel = (m: Mailbox) => {
    const state = ({queued:'认证排队中',running:'正在认证',passed:m.auth_imap && m.auth_smtp ? '最近认证通过' : '认证结果待核实',failed:'认证失败',interrupted:'需重新认证'} as Record<string,string>)[m.auth_state ?? '']
    return (m.enabled ? '已启用' : '已停用') + ' · ' + (state ?? '连接未验证')
}
const rights = (m: Grant | Mailbox) => [m.read && '读取', m.send && '发送', m.manage && '管理'].filter(Boolean).join(' / ') || '无权限'
const employeeName = (actor: string) => employees.value.find(e => 'erp-' + e.id === actor)?.name ?? actor
const reset = () => { credential.value = ''; modal.value = null; selected.value = null; confirmAll.value = false }
async function refresh() {
    busy.value = true
    try {
        const { data } = await axios.get(base + '/data', { headers: { Accept: 'application/json' } })
        online.value = data.online === true
        admin.value = props.canAdmin && data.admin === true
        rows.value = data.mailboxes ?? []; shared.value = admin.value ? data.shared ?? [] : []; employees.value = admin.value ? data.employees ?? [] : []
    } catch { online.value = false; rows.value = []; shared.value = []; employees.value = []; admin.value = false }
    finally { busy.value = false }
}
onMounted(refresh)
onBeforeUnmount(reset)
onDeactivated(reset)
function openCreate(type = 'personal') {
    reset(); address.value = ''; kind.value = type; days.value = 30; feedback.value = ''; modal.value = 'create'
}
function openEdit(m: Mailbox) {
    reset(); selected.value = m; address.value = m.address; kind.value = m.kind; days.value = m.sync_days; feedback.value = ''; modal.value = 'edit'
}
function openGrant(m: Mailbox, grant?: Grant) {
    reset(); selected.value = m; employee.value = grant ? Number(grant.actor.replace(/^erp-/, '')) : null
    permission.value = grant ? { read: grant.read, send: grant.send, manage: grant.manage } : { read: false, send: false, manage: false }
    feedback.value = ''; modal.value = 'grant'
}
async function mutate(path: string, data: Record<string, unknown>, close = false) {
    if (busy.value || !online.value || props.settingsLocked) return
    busy.value = true; feedback.value = ''; error.value = false
    try {
        const response = await axios.post(base + path, data, { headers: { Accept: 'application/json' } })
        if (response.data.ok !== true) throw new Error('not confirmed')
        feedback.value = response.data.message
        if (close) reset()
    } catch (e: unknown) {
        error.value = true
        feedback.value = axios.isAxiosError(e) && typeof e.response?.data?.message === 'string' ? e.response.data.message : '操作未确认，请核对权限及服务状态。'
    } finally { credential.value = ''; busy.value = false }
    await refresh()
}
function save() {
    if (!credential.value || (days.value === 0 && !confirmAll.value)) return
    if (modal.value === 'create') void mutate('/provision', { address: address.value, password: credential.value, kind: kind.value, sync_days: days.value, confirm_all: confirmAll.value }, true)
    else if (selected.value) void mutate('/' + selected.value.id + '/settings', { password: credential.value, sync_days: days.value, confirm_all: confirmAll.value }, true)
}
function saveGrant() {
    if (props.sharedActions && selected.value && employee.value !== null) void mutate('/' + selected.value.id + '/grants', { employee_id: employee.value, ...permission.value }, true)
}
</script>

<template>
  <Head title="邮箱配置 · BYL ERP" />
  <AuthenticatedLayout title="邮箱配置" :breadcrumbs="['BYL ERP', '邮件', '邮箱配置']">
    <MailSignatureSettings />
    <section class="exmail-directory">
      <header class="directory-hero"><div><div class="eyebrow">EXMAIL / CENTRAL SETTINGS</div><h1>邮箱配置</h1>
        <p class="sub">管理 ERP 邮箱入口配对和已接入的同步来源。配对不会新建邮箱或重新收取。</p></div>
        <div class="directory-actions"><a v-if="supportEnrollment" class="directory-btn" href="/exmail/settings/support">Support 配置</a>
        <Link class="directory-btn" :href="canAdmin ? '/mail?view=mailboxes' : '/mail'">返回邮箱总览</Link></div>
      </header>
      <p v-if="!online" class="directory-notice warn" role="status">邮箱配置服务尚未启用或暂无法访问；未验证的连接不显示为正常。</p>
      <p v-if="feedback" :class="['directory-notice', { warn: error }]" role="status">{{ feedback }}</p>
      <div class="config-grid">
        <section v-if="canAdmin" class="directory-box settings">
          <h2>ERP 员工 → 邮箱入口</h2>
          <p class="muted small">ERP 员工身份决定访问入口；邮箱登录地址不是权限。</p>
          <label v-for="pair in pairs" :key="pair.mailbox.id + pair.grant.actor" class="map-row">
            <strong>{{ employeeName(pair.grant.actor) }}</strong>
            <select disabled :aria-label="employeeName(pair.grant.actor) + ' 的邮箱入口'">
              <option>{{ pair.mailbox.address }} · {{ rights(pair.grant) }}</option>
            </select>
          </label>
          <p v-if="!pairs.length" class="directory-notice small">没有可从当前配置接口读取的员工配对。未开放的配对不会模拟保存。</p>
          <label v-if="shared.length" class="map-row"><strong>选择邮箱入口</strong>
            <select v-model="pairMailbox" :disabled="!sharedActions || busy"><option value="">请选择</option>
              <option v-for="sharedMailbox in shared" :key="sharedMailbox.id" :value="sharedMailbox.id">{{ sharedMailbox.address }}</option>
            </select>
          </label>
          <div class="directory-actions config-footer">
            <button type="button" class="directory-btn" :disabled="!modal || busy" @click="reset">取消本次改动</button>
            <button type="button" class="directory-btn primary" :disabled="busy || !online || !admin || !sharedActions || !chosenPair"
              @click="chosenPair && openGrant(chosenPair)">配置配对</button>
          </div>
        </section>
        <section class="directory-box settings">
          <h2>{{ canAdmin ? '真实邮箱与同步来源' : '我的邮箱与同步来源' }} · {{ sourceRows.length }} 个入口</h2>
          <p class="muted small">状态来自已有配置。别名不新增同步或归档；未配置项的连接检查不可用。</p>
          <div v-for="source in sourceRows" :key="source.address" class="setting-row">
            <strong>{{ source.name }}</strong>
            <div><span>{{ source.address }}</span><br>
              <small class="muted">{{ source.mailbox ? connectionLabel(source.mailbox) : source.name === 'Support' && supportIndex ? '已启用收件索引 · 认证状态未验证' : '未配置或未授权' }}</small>
              <small v-if="source.mailbox" class="muted"> · {{ scopeLabel(source.mailbox.sync_days) }}</small>
              <small v-if="source.mailbox" class="muted"> · {{ rights(source.mailbox) }}</small>
            </div>
            <div class="directory-actions">
              <Link v-if="source.mailbox?.workspace" class="directory-btn" :href="'/mail/workspace/' + source.mailbox.id">打开工作台</Link>
              <button v-if="source.mailbox && ((source.mailbox.kind === 'personal' && source.mailbox.manage) || (admin && source.mailbox.kind !== 'personal'))"
                class="directory-btn" type="button" :disabled="busy || !online || settingsLocked || source.mailbox.enabled" @click="openEdit(source.mailbox)">配置</button>
              <button class="directory-btn" type="button"
                :disabled="!source.mailbox || busy || !online || settingsLocked || !((source.mailbox.kind === 'personal' && source.mailbox.manage) || (admin && source.mailbox.kind !== 'personal')) || ['queued','running'].includes(source.mailbox.auth_state ?? '')"
                @click="source.mailbox && mutate('/'+source.mailbox.id+'/test',{})">连接检查</button>
              <template v-if="source.mailbox && admin && shared.some(mailbox => mailbox.id === source.mailbox?.id)">
                <button v-for="grant in source.mailbox.grants" :key="grant.actor" class="directory-btn" type="button"
                  :disabled="busy || !sharedActions" @click="source.mailbox && openGrant(source.mailbox, grant)">{{ employeeName(grant.actor) }}</button>
                <button class="directory-btn" type="button" :disabled="busy || !sharedActions" @click="source.mailbox && openGrant(source.mailbox)">管理授权</button>
              </template>
            </div>
          </div>
          <p v-if="!sourceRows.length" class="directory-notice small">当前账号没有可查看的邮箱配置。</p>
          <p class="directory-notice small directory-foot">不回显凭据。查看或改入口配对不会移动已归档的邮件。</p>
          <div class="directory-actions">
            <button class="directory-btn primary" type="button" :disabled="!online || busy || settingsLocked" @click="openCreate()">＋ 配置邮箱</button>
            <button v-if="admin" class="directory-btn" type="button" :disabled="!online || busy || !sharedActions" @click="openCreate('shared')">＋ 新增共享邮箱</button>
            <button class="directory-btn" type="button" :disabled="busy" @click="refresh">刷新状态</button>
          </div>
        </section>
      </div>
      <section class="directory-box settings directory-foot">
        <h2>默认发件设置</h2>
        <div class="mail-body mvp-form-grid">
          <label>默认邮箱<select aria-label="默认邮箱" :disabled="busy || !defaultRows.length || !sharedActions" :value="defaultRows.find(m=>m.default)?.id ?? ''" @change="mutate('/'+($event.target as HTMLSelectElement).value+'/default',{})"><option disabled value="">请选择已启用邮箱</option><option v-for="m in defaultRows" :key="m.id" :value="m.id">{{ m.address }}</option></select></label>
          <label>邮件签名<input readonly value="由邮件中心模板与签名模块管理"></label></div>
      </section>
      <div v-if="modal" class="mail-overlay" @click.self="!busy && reset()"><section class="mail-dialog mail-panel" role="dialog" aria-modal="true" aria-labelledby="mail-title"><header><h3 id="mail-title">{{ modal === 'grant' ? '共享邮箱授权' : '配置邮箱' }}</h3><button class="mvp-button" :disabled="busy" @click="reset">关闭</button></header>
        <form v-if="modal !== 'grant'" class="mail-body mvp-form" @submit.prevent="save">
          <p v-if="error && feedback" class="mail-warning" role="alert">{{ feedback }}</p>
          <div class="mvp-form-grid"><label>邮箱地址<input v-model="address" type="email" required :readonly="modal==='edit'" autocomplete="off"></label>
          <label>客户端授权密码<input v-model="credential" type="password" required autocomplete="new-password" maxlength="1024"></label>
          <label>IMAP（TLS）<input readonly value="imap.exmail.qq.com:993"></label><label>SMTP（TLS）<input readonly value="smtp.exmail.qq.com:465"></label>
          <label>首次同步范围<select v-model.number="days"><option :value="30">最近30天（建议）</option><option :value="90">最近90天</option><option :value="365">最近一年</option><option :value="0">全部（需确认）</option></select></label>
          <label>邮箱类型<select v-model="kind" :disabled="modal==='edit' || !admin"><option value="personal">个人工作邮箱</option><option v-if="admin" value="shared">部门共享邮箱</option><option v-if="admin" value="public">公司公共邮箱</option></select></label></div>
          <label v-if="days===0"><input v-model="confirmAll" type="checkbox"> 确认选择全部历史邮件范围（暂不导入）</label><p class="mail-warning">保存配置不会自动导入历史邮件或发送邮件。授权密码不回显。</p>
          <div class="mail-actions"><button type="button" class="mvp-button" :disabled="busy" @click="reset">取消</button><button class="mvp-button mvp-button-primary" :disabled="busy || !credential || (days===0 && !confirmAll)">保存配置</button></div>
        </form>
        <form v-else class="mail-body mvp-form" @submit.prevent="saveGrant"><p v-if="error && feedback" class="mail-warning" role="alert">{{ feedback }}</p><p>{{ selected?.address }}</p><label>选择 ERP 员工<select v-model.number="employee" required><option :value="null" disabled>选择员工</option><option v-if="employee !== null && !employees.some(e=>e.id===employee)" :value="employee">已离职或不可用员工（{{ employee }}）</option><option v-for="e in employees" :key="e.id" :value="e.id">{{ e.name }}</option></select></label>
          <div class="mail-actions"><label><input v-model="permission.read" type="checkbox"> 读取邮件</label><label><input v-model="permission.send" type="checkbox"> 发送邮件</label><label><input v-model="permission.manage" type="checkbox"> 管理配置</label></div>
          <div class="mail-actions"><button type="button" class="mvp-button" :disabled="busy" @click="reset">取消</button><button class="mvp-button mvp-button-primary" :disabled="busy || employee===null">保存配对</button></div></form>
      </section></div>
    </section>
  </AuthenticatedLayout>
</template>

<style scoped>
.mailbox-page{display:grid;gap:12px}.mail-actions,.mail-tabs{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.mail-panel{background:var(--byl-surface,#fff);border:1px solid var(--byl-border-subtle,#dce4e7);border-radius:8px;overflow:hidden}
.mail-panel header{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 14px;border-bottom:1px solid var(--byl-border-subtle,#dce4e7)}
.mail-panel h3{margin:0;font-size:14px}.mail-panel footer{padding:10px 14px;font-size:12px;color:var(--byl-text-secondary,#667881);border-top:1px solid var(--byl-border-subtle,#dce4e7)}
.mail-body{padding:14px}.mail-scroll{overflow:auto}.mail-scroll table{border-collapse:collapse;min-width:660px;width:100%;text-align:left}.mail-scroll th,.mail-scroll td{padding:10px 12px;border-bottom:1px solid var(--byl-border-subtle,#dce4e7)}.mail-scroll th{font-size:12px;color:var(--byl-text-secondary,#667881)}.mail-scroll small{display:block;color:var(--byl-text-secondary,#667881)}
.mail-warning,.mail-notice{margin:0;padding:9px 12px;border-radius:6px;border:1px solid var(--byl-border-subtle,#dce4e7);font-size:13px}.mail-warning{color:#805719;background:#fff7e5}.mail-notice{color:var(--byl-accent-hover,#174b50);background:#e8f2f1}
.mail-overlay{position:fixed;inset:0;display:grid;place-items:center;z-index:100;background:#20313b66;padding:16px}.mail-dialog{width:min(650px,100%);max-height:90vh;overflow:auto}.mail-dialog .mvp-form{display:grid;gap:12px}
@media(max-width:700px){.mailbox-page .mvp-page-heading{flex-wrap:wrap}.mail-body.mvp-form-grid{grid-template-columns:1fr}}
</style>
