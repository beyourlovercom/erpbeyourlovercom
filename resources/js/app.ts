import { createInertiaApp, router, usePage } from '@inertiajs/vue3'
import type { Page } from '@inertiajs/core'
import { isPilotPage } from './lib/workspaceKeepAlivePilot'
import { createApp, h } from 'vue'
import type { DefineComponent, VNode } from 'vue'
import { installAssetRecovery } from './lib/assetRecovery'

import { handleHttpFeedback } from './lib/httpFeedback'

installAssetRecovery()
router.on('httpException', event => handleHttpFeedback(event.detail.response))

// Load only the requested ERP page. Importing all pages eagerly made every
// first navigation pay for unrelated order, warehouse, accounting and admin UI.
const pages = import.meta.glob<{ default: DefineComponent }>('./Pages/**/*.vue')

createInertiaApp({
    resolve: async (name, requestedPage) => {
        const load = pages[`./Pages/${name}.vue`]
        if (!load) throw new Error('ERP page component not found: ' + name)
        const component = (await load()).default
        if (requestedPage?.props.workspaceKeepAlivePilot === true && ['Orders/Master','Orders/Index'].includes(name)) {
            const Host = (await import('./Components/AppShell/WorkspaceKeepAlivePilot.vue')).default
            ;(component as unknown as {layout?: (render: typeof h, child: VNode) => VNode}).layout = (render: typeof h, child: VNode) => {
                const page = usePage() as unknown as Page
                if (!isPilotPage(page)) return child
                const actor=(page.props.auth as {user?:{id?:number}})?.user?.id
                return render(Host,{child,key:String(actor)+':'+String(page.version)})
            }
        }
        return component
    },
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) }).use(plugin).mount(el)
    },
})
