// Run: node tests/e2e/shell/mail-workspace-focus.fixture.mjs
// Real MailWorkspace.vue, with the shell wrapper and mailbox APIs stubbed.
import { chromium } from '@playwright/test'
import assert from 'node:assert/strict'
import { mkdtemp, realpath, rm, symlink, writeFile } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import vue from '@vitejs/plugin-vue'
import { createServer } from 'vite'

const repo = await realpath(fileURLToPath(new URL('../../../', import.meta.url)))
const temp = await mkdtemp(path.join(tmpdir(), 'erp-mail-r4-'))
let server
try {
    await symlink(path.join(repo, 'node_modules'), path.join(temp, 'node_modules'), process.platform === 'win32' ? 'junction' : 'dir')
    await writeFile(path.join(temp, 'index.html'), '<!doctype html><meta charset="utf-8"><style>body{margin:0}.shell-content{padding:10px}</style><div id="app"></div><script type="module" src="/entry.js"></script>')
    const component = path.join(repo, 'resources/js/Pages/Identity/Account/MailWorkspace.vue').replaceAll('\\', '/')
    await writeFile(path.join(temp, 'entry.js'), [
        "import {createApp} from 'vue';",
        'import Workspace from ' + JSON.stringify('/@fs/' + component) + ';',
        "createApp(Workspace,{account:{id:'fixture',address:'support@example.test',send:true,manage:true,sync_days:30,enabled:true},canOrders:false,workspaceBase:'/fixture',directoryUrl:'/exmail'}).mount('#app');",
    ].join('\n'))
    server = await createServer({
        configFile: false,
        root: temp,
        clearScreen: false,
        plugins: [vue(), {
            name: 'mail-workspace-fixture-layout', enforce: 'pre',
            resolveId(id, importer) {
                if (!importer?.includes('MailWorkspace.vue')) return
                if (id.endsWith('/AuthenticatedLayout.vue')) return '\0fixture-layout'
                if (id === '@inertiajs/vue3') return '\0fixture-head'
            },
            load(id) {
                if (id === '\0fixture-layout') return "import { h } from 'vue'; export default { setup(_, {slots}) { return () => h('main', {class: 'shell-content'}, slots.default?.()); } };"
                if (id === '\0fixture-head') return 'export const Head={render(){return null}};'
            }
        }],
        server: { host: '127.0.0.1', port: 0, fs: { allow: [repo, temp] } }
    })
    await server.listen()
    const address = server.httpServer.address()
    const url = 'http://127.0.0.1:' + address.port + '/'
 const b = await chromium.launch();
 try{
 const p=await b.newPage({viewport:{width:1440,height:850}});
 const errors=[];p.on('pageerror',e=>errors.push(e.message));
 let requests=[];
 const rows=Array.from({length:120},(_,i)=>({id:String(i),subject:'Subject '+i,from:'Sender <staff@example.test>',to:'support@example.test',date_header:'Thu, 17 Dec 2026 04:00:00 +0000',snippet:' First line\nsecond line ',files:1,...(i===1?{unread:true}:{})}));
 await p.route('**/fixture/**',async route=>{
   const req=route.request(), path=new URL(req.url()).pathname;
   let value={};
   if(path==='/fixture/folders/inbox')value={items:rows,next:undefined};
   else if(path==='/fixture/tags')value=req.method()==='GET'?{tags:[],total:0}:{marks:{}};
   else if(path.startsWith('/fixture/sync/'))value={state:'idle',completed:0,message_count:120};
   else if(path.startsWith('/fixture/messages/'))value={text:'Original body &nbsp; <literal>.\n'.repeat(110),message_id:'<fixture@example.test>',attachments:[{part:1,name:'original.png'}]};
   else if(path==='/fixture/outbox'){requests.push(req.postDataJSON());value={id:'simulated',status:'submitted'};}
   else {await route.abort();return;}
   await route.fulfill({json:value});
 });
 const ensure=async (loc)=>await loc.waitFor({state:'visible'});
 await p.goto(url);
 await ensure(p.locator('.mailrow').first());
 assert.equal(await p.locator('.mailrow.unread').count(),1);
 assert.equal(await p.locator('.date-group').count(),1);
 assert.equal(await p.locator('.mailrow').first().locator('.snippet').last().innerText(),'· First line');
 const list=p.locator('.rows');
 await list.evaluate(e=>e.scrollTop=550);
 const row=p.locator('.mailrow').nth(20);await row.scrollIntoViewIfNeeded();
 const listTop=await list.evaluate(e=>e.scrollTop);
 await row.click();
 await ensure(p.locator('.detail-scroll'));
 assert.equal(await list.evaluate(e=>e.scrollTop),listTop);
 const read=p.locator('.detail-scroll');
 await read.evaluate(e=>e.scrollTop=500);
 const bodyTop=await read.evaluate(e=>e.scrollTop);
 assert(bodyTop>0);
 await p.getByRole('button',{name:'邮件全屏'}).click();
 assert.equal(await p.locator('.mail-workspace-page').evaluate(e=>getComputedStyle(e).position),'fixed');
 assert.equal(await read.evaluate(e=>e.scrollTop),bodyTop);
 await p.keyboard.press('Escape');
 assert.equal(await p.locator('.mail-workspace-page.maximized').count(),0);
 assert.equal(await read.evaluate(e=>e.scrollTop),bodyTop);
 await p.getByRole('button',{name:'↶ 回复'}).click();
 const dialog=p.getByRole('dialog',{name:'回复'});await ensure(dialog);
 assert.equal(await dialog.locator('details').getAttribute('open'),null);
 await dialog.getByLabel('显示或收起原邮件文字').click();
 assert((await dialog.locator('pre').innerText()).includes('Original body &nbsp; <literal>.'));
 assert.equal(await dialog.locator('pre img').count(),0);
 assert.equal(await dialog.getByText('附带 original.png').count(),0);
 await dialog.getByLabel('正文').fill('My response');
 p.once('dialog',d=>d.accept());
 await dialog.getByRole('button',{name:'提交发送'}).click();
 await dialog.waitFor({state:'hidden'});
 assert.equal(requests.length,1);
 assert.equal(requests[0].reply_to,'20');
 assert.equal(requests[0].message.attachments.length,0);
 assert(requests[0].message.body.includes('My response\n\n'));
 assert(requests[0].message.body.includes('> Original body &nbsp; <literal>.'));
 await p.setViewportSize({width:390,height:844});
 await ensure(p.getByRole('button',{name:'返回列表'}));
 await p.getByRole('button',{name:'返回列表'}).click();
 await ensure(p.locator('.mailrow').first());
 assert(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
 assert.deepEqual(errors,[]);
 console.log('R4 Vue browser fixture: columns/unread/first line, scroll positions, full screen/Esc, inert quote and confirmation/attachment contract, mobile back PASS');
 }finally{await b.close();}
} finally {
    await server?.close()
    await rm(temp, { recursive: true, force: true })
}
