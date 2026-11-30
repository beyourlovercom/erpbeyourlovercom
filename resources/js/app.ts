import { createInertiaApp, router, usePage } from '@inertiajs/vue3'
import type { Page } from '@inertiajs/core'
import { isPilotHostPage, pilotLease, pilotVisitStarted, pilotVisitFinished, pilotWriteStarted, pilotWriteFinished, clearPilotPages } from './lib/workspaceKeepAlivePilot'
import { workspaceKey } from './lib/workspaceTabs'
import { clearAccountWorkspaces } from './lib/workspaceAccountPreferences'
import { workspaceHotCache } from './lib/workspaceHotCache'
import axios from 'axios'
import { createApp, h } from 'vue'
import type { DefineComponent, VNode } from 'vue'
import { installAssetRecovery } from './lib/assetRecovery'

import { handleHttpFeedback } from './lib/httpFeedback'

installAssetRecovery()
const pilotEnabled=()=>usePage().props?.workspaceKeepAlivePilot===true
let workspaceActor:number|null=null
router.on('navigate',event=>{
    const actor=(event.detail.page.props.auth as {user?:{id?:number}})?.user?.id??null
    if(actor===null||(workspaceActor!==null&&actor!==workspaceActor))clearAccountWorkspaces()
    workspaceActor=actor
})

router.on('httpException', event => {
    if (pilotEnabled() && [401,403,419].includes(event.detail.response.status)) {
        clearPilotPages(); workspaceHotCache.clear()
    }
    return handleHttpFeedback(event.detail.response)
})
// Track authoritative visits and business writes centrally. Cached tab visits
// use router.push and do not enter this network-visit lifecycle.
router.on('start',event=>{if(pilotEnabled())pilotVisitStarted(event.detail.visit)})
router.on('finish',event=>{
    pilotVisitFinished(event.detail.visit)
    if(pilotEnabled() && event.detail.visit.method!=='get') {
        pilotWriteFinished(event.detail.visit, workspaceKey(usePage().url))
        workspaceHotCache.clear()
    }
})
const isBusinessWrite=(config:{method?:string;url?:string})=>
    !['get','head','options'].includes((config.method??'get').toLowerCase()) && !/^\/ui\/preferences\//.test(config.url??'')
axios.interceptors.request.use(config=>{if(pilotEnabled()&&isBusinessWrite(config))pilotWriteStarted(config);return config})
const finishWrite=(config?:{method?:string;url?:string})=>{
    if(config&&isBusinessWrite(config)){
        pilotWriteFinished(config,workspaceKey(usePage().url??''));if(pilotEnabled())workspaceHotCache.clear()
    }
}
axios.interceptors.response.use(response=>{finishWrite(response.config);return response},error=>{
    finishWrite(error.config)
    if(pilotEnabled()&&[401,403,419].includes(error.response?.status)){clearPilotPages();workspaceHotCache.clear()}
    return Promise.reject(error)
})

// Load only the requested ERP page. Importing all pages eagerly made every
// first navigation pay for unrelated order, warehouse, accounting and admin UI.
const pages = import.meta.glob<{ default: DefineComponent }>('./Pages/**/*.vue')

createInertiaApp({
    resolve: async (name, requestedPage) => {
        const load = pages[`./Pages/${name}.vue`]
        if (!load) throw new Error('ERP page component not found: ' + name)
        const component = (await load()).default
        if (requestedPage && isPilotHostPage(requestedPage)) {
            const Host = (await import('./Components/AppShell/WorkspaceKeepAlivePilot.vue')).default
            ;(component as unknown as {layout?: (render: typeof h, child: VNode) => VNode}).layout = (render: typeof h, child: VNode) => {
                const page = usePage() as unknown as Page
                if (!isPilotHostPage(page)) return child
                const actor=(page.props.auth as {user?:{id?:number}})?.user?.id
                return render(Host,{child,key:String(actor)+':'+String(page.version)+':'+(pilotLease(page)?.scope??'invalid')})
            }
        }
        return component
    },
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) }).use(plugin).mount(el)
    },
})
