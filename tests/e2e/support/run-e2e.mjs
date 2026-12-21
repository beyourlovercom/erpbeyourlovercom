import { writeFile, mkdir, realpath } from 'node:fs/promises';
import { spawn, execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { once } from 'node:events';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import {
    assertNotAborted,
    assertRuntimeEnvironment,
    cleanupDisposableRun,
    createDisposableRun,
    resolveLocalPlaywrightCli,
    runManagedChild,
} from './e2e-environment.mjs';

let activeRun;
let mailFixture;
const abortController = new AbortController();

for (const signal of ['SIGINT', 'SIGTERM', 'SIGHUP']) {
    process.once(signal, () => abortController.abort(new Error('Process signal received.')));
}

async function runLifecycleFixture(mode, controlPath) {
    activeRun = await createDisposableRun();
    await writeFile(controlPath, activeRun.runRoot, { mode: 0o600 });

    if (mode === 'failure') throw new Error('Requested lifecycle failure fixture.');
    if (mode === 'timeout') {
        await runManagedChild(process.execPath, ['-e', 'setTimeout(() => {}, 10000)'], {
            signal: abortController.signal,
            timeout: 50,
            stdio: 'ignore',
        });
    }
    if (mode === 'signal') {
        await new Promise((resolve, reject) => {
            const keepAlive = setInterval(() => {}, 1_000);
            abortController.signal.addEventListener('abort', () => {
                clearInterval(keepAlive);
                reject(new Error('Signal fixture stopped.'));
            }, { once: true });
        });
    }
}

async function runFoundation() {
    const playwrightCli = resolveLocalPlaywrightCli();
    activeRun = await createDisposableRun();
    const { browserCache, databasePath, env, runRoot } = activeRun;
    if(['billing-manager-core','billing-manager-finance'].includes(process.env.BYL_E2E_SUITE)) env.ERP_BILLING_MANAGER_ENABLED='true';
    if(process.env.BYL_E2E_SUITE==='billing-manager-finance') env.ERP_BILLING_MANAGER_FINANCE_ENABLED='true';
    if (process.env.BYL_E2E_SUITE === 'mailbox-offline') env.BYL_MAIL_CENTER_PILOT = 'false';
    if (['ticket-os'].includes(process.env.BYL_E2E_SUITE)) env.ERP_TICKET_OS_ENABLED = 'true';
    if (process.env.BYL_E2E_SUITE === 'ticket-os' && process.env.BYL_E2E_TICKET_SIMPLE === '1') env.ERP_TICKET_OS_SIMPLE_OPERATIONS_ENABLED = 'true';
    if (process.env.BYL_E2E_SUITE === 'ticket-os' && process.env.BYL_E2E_TICKET_MAIL === '1') {
        Object.assign(env, { ERP_TICKET_OS_SUPPORT_MAIL_INTEGRATION_ENABLED:'true', ERP_TICKET_OS_SUPPORT_REPLY_RECEIPTS_ENABLED:'true',
            SUPPORT_TRIAGE_ENABLED:'true', SUPPORT_TRIAGE_MAILBOX_ID:'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            SUPPORT_TRIAGE_VITA_ID:'1', SUPPORT_MAIL_THREAD_SUGGESTIONS:'true' });
    }
    if (process.env.BYL_E2E_SUITE === 'orders-master') {
        env.ERP_ORDER_FIELD_REGISTRY_LOCAL_PILOT = 'true';
    }
    if (process.env.BYL_E2E_SUITE === 'workspace-performance') {
        Object.assign(env,{ERP_WORKSPACE_KEEPALIVE_PILOT:'true',ERP_WORKSPACE_KEEPALIVE_EXPANDED:'true'})
    }
    if (process.env.BYL_E2E_SUITE === 'kol-smart-local') {
        Object.assign(env, {
            ANDY_CORE_UAT_FAKE: 'true',
            ANDY_CORE_CONNECTION_KEY: 'beyourlover.com',
            KOL_SMART_INPUT_SHAPE_ENABLED: 'false',
            KOL_SMART_INPUT_DEV_ENABLED: 'false',
        });
    }

    process.stdout.write(`E2E_RUN_ROOT=${runRoot}\n`);
    process.stdout.write(`E2E_DATABASE_PATH=${databasePath}\n`);
    process.stdout.write(`E2E_BROWSER_CACHE=${browserCache}\n`);
    process.stdout.write('E2E_RUN_ROOT_OUTSIDE_REPOSITORY=true\n');

    assertRuntimeEnvironment(env, runRoot);
    assertNotAborted(abortController.signal);
    await runManagedChild('npm', ['run', 'build'], { env, signal: abortController.signal });
    assertNotAborted(abortController.signal);
    await runManagedChild('php', ['tests/e2e/support/provision-users.php', '--runtime-preflight'], {
        env,
        signal: abortController.signal,
    });
    assertNotAborted(abortController.signal);
    await runManagedChild('php', ['artisan', 'migrate', '--force'], { env, signal: abortController.signal });
    assertRuntimeEnvironment(env, runRoot, { allowPopulatedDatabase: true });
    assertNotAborted(abortController.signal);
    await runManagedChild('php', ['tests/e2e/support/provision-users.php'], { env, signal: abortController.signal });
    assertNotAborted(abortController.signal);
    const suite = process.env.BYL_E2E_SUITE ?? 'all';
    if (suite === 'mailbox-pilot' && process.env.BYL_E2E_MAIL_PRIVATE_FIXTURE === '1') {
        assertRuntimeEnvironment(env,runRoot,{allowPopulatedDatabase:true});
        const admin=execFileSync('php',['-r',
            '$db=new PDO("sqlite:".getenv("DB_DATABASE"));$s=$db->prepare("SELECT id FROM users WHERE name=?");$s->execute(["E2E Authorized"]);echo $s->fetchColumn();'],
            {env,encoding:'utf8'}).trim();
        if (admin !== '1') throw new Error('Expected fresh isolated administrator ID');
        // Explicit bounded cross-device fixture, never the permanent service port.
        const privateRoot=await realpath('/Users/a/AI/uat/byl-mail-center-w6-20261215');
        Object.assign(env,{
            BYL_MAIL_CENTER_PILOT:'true',
            BYL_MAIL_CENTER_ENDPOINT:'https://100.99.21.57:18747',
            BYL_MAIL_CENTER_TRANSPORT:'private_tls',
            BYL_MAIL_CENTER_PRIVATE_PEER:'100.99.21.57',
            BYL_MAIL_CENTER_PRIVATE_CA:path.join(privateRoot,'simple-private-ca.pem'),
            BYL_MAIL_CENTER_SIGNING_KEY:'',
            BYL_MAIL_CENTER_SIGNING_KEY_FILE:path.join(privateRoot,'api-signing.key'),
        });
        process.stdout.write('MAIL_PRIVATE_FIXTURE_ISOLATED_ADMIN_VERIFIED\n');
    } else if (suite === 'mailbox-pilot') {
        const python = process.env.BYL_MAIL_TEST_PYTHON;
        if (!python || !path.isAbsolute(python)) throw new Error('Isolated Python test runtime required');
        assertRuntimeEnvironment(env,runRoot,{allowPopulatedDatabase:true});
        const fixtureRoot=path.join(runRoot,'byl-mail-fixture-browser');
        await mkdir(fixtureRoot,{mode:0o700});
        const rawSigningKey=randomBytes(32);
        const signingKey=rawSigningKey.toString('base64');
        const signingKeyFile=path.join(await realpath(fixtureRoot),'erp-signing.key');
        await writeFile(signingKeyFile,rawSigningKey,{mode:0o600,flag:'wx'});
        const admin=execFileSync('php',['-r',
            '$db=new PDO("sqlite:".getenv("DB_DATABASE"));$s=$db->prepare("SELECT id FROM users WHERE name=?");$s->execute(["E2E Authorized"]);echo $s->fetchColumn();'],
            {env,encoding:'utf8'}).trim();
        if (!/^\d+$/.test(admin)) throw new Error('Synthetic admin missing');
        mailFixture=spawn(python,['apps/byl-mail-center/tests/serve_fixture.py'],{
            env:{...env,BYL_FIXTURE_ROOT:fixtureRoot,BYL_FIXTURE_SIGNING_KEY:signingKey,BYL_FIXTURE_ADMIN:'erp-'+admin,PYTHONDONTWRITEBYTECODE:'1'},
            stdio:['ignore','pipe','inherit'],
        });
        const port=await new Promise((resolve,reject)=>{
            const timeout=setTimeout(()=>reject(new Error('Fixture readiness timeout')),10000);
            mailFixture.once('error',e=>{clearTimeout(timeout);reject(e)});
            mailFixture.once('exit',()=>{clearTimeout(timeout);reject(new Error('Fixture stopped before readiness'))});
            mailFixture.stdout.once('data',data=>{
                clearTimeout(timeout);
                const result=data.toString().trim();
                if (!/^\d+$/.test(result)) reject(new Error('Invalid loopback readiness'));
                else resolve(result);
            });
        });
        Object.assign(env,{BYL_MAIL_CENTER_PILOT:'true',BYL_MAIL_CENTER_ENDPOINT:'http://127.0.0.1:'+port,BYL_MAIL_CENTER_SIGNING_KEY:'',BYL_MAIL_CENTER_SIGNING_KEY_FILE:signingKeyFile});
    }

    if (!['all', 'module-rbac', 'kol-role', 'kol-smart-local', 'tracking-ux', 'oms-import', 'orders-master', 'global-grid', 'rejection-visual', 'order-contact', 'workspace-performance', 'product-tags', 'blog-publishing', 'ticket-os', 'mailbox-offline', 'mailbox-pilot', 'logistics-cost-control', 'billing-manager-core','billing-manager-finance'].includes(suite)) {
        throw new Error('BYL_E2E_SUITE must be all, kol-role, tracking-ux, oms-import, orders-master, global-grid or rejection-visual.');
    }
    if (suite === 'global-grid' || suite === 'rejection-visual') {
        await runManagedChild('php', ['tests/e2e/support/provision-global-grid.php'], {
            env, signal: abortController.signal,
        });
    }
    if (suite === 'rejection-visual') {
        await runManagedChild('php', ['tests/e2e/support/provision-rejection-visual.php'], {
            env, signal: abortController.signal,
        });
    }
    const testArgs = suite === 'ticket-os'
        ? [playwrightCli,'test','tests/e2e/customers/ticket-os.spec.ts','--project=chromium','--timeout=90000']
        : suite === 'billing-manager-finance'
        ? [playwrightCli,'test','tests/e2e/shell/billing-manager-finance.spec.ts','--project=chromium','--timeout=90000']
        : suite === 'mailbox-pilot'
        ? [playwrightCli,'test','tests/e2e/shell/mailbox-pilot.spec.ts','--project=chromium','--timeout=45000']
        : suite === 'mailbox-offline'
        ? [playwrightCli,'test','tests/e2e/shell/mailbox-offline.spec.ts','--project=chromium','--timeout=45000']
        : suite === 'billing-manager-core'
        ? [playwrightCli,'test','tests/e2e/shell/billing-manager-core.spec.ts','--project=chromium','--timeout=90000']
        : suite === 'logistics-cost-control'
        ? [playwrightCli,'test','tests/e2e/shell/logistics-cost-control.spec.ts','--project=chromium','--timeout=90000']
        : suite === 'blog-publishing'
        ? [playwrightCli,'test','tests/e2e/shell/blog-publishing.spec.ts','--project=chromium','--timeout=90000']
        : suite === 'product-tags'
        ? [playwrightCli,'test','tests/e2e/shell/product-tags.spec.ts','--project=chromium','--timeout=90000']
        : suite === 'workspace-performance'
        ? [playwrightCli,'test','tests/e2e/shell/workspace-performance.spec.ts','--project=chromium','--timeout=90000']
        : suite === 'module-rbac'
        ? [playwrightCli, 'test', 'tests/e2e/authorization/module-rbac.spec.ts', '--project=chromium', '--timeout=45000']
        : suite === 'order-contact'
        ? [playwrightCli, 'test', 'tests/e2e/orders/order-contact-browser.spec.ts', '--project=chromium', '--timeout=45000']
        : suite === 'kol-smart-local'
        ? [playwrightCli, 'test', 'tests/e2e/orders/kol-smart-local.spec.ts', '--project=chromium', '--timeout=90000']
        : suite === 'rejection-visual'
        ? [playwrightCli, 'test', 'tests/e2e/global-grid/rejection-visual.spec.ts', '--project=chromium', '--timeout=90000']
        : suite === 'global-grid'
        ? [playwrightCli, 'test', 'tests/e2e/global-grid/global-grid-pilot.spec.ts', '--project=chromium', '--timeout=90000']
        : suite === 'oms-import'
        ? [playwrightCli, 'test', 'tests/e2e/orders/oms-import-browser.spec.ts', '--project=chromium', '--timeout=90000']
        : suite === 'orders-master'
        ? [playwrightCli, 'test', 'tests/e2e/orders/orders-master-browser.spec.ts', '--project=chromium', '--timeout=90000']
        : suite === 'kol-role'
        ? [playwrightCli, 'test', 'tests/e2e/orders/kol-role-isolation.spec.ts', '--project=chromium', '--timeout=90000']
        : suite === 'tracking-ux'
            ? ['tests/e2e/support/tracking-ux-browser.mjs']
            : [playwrightCli, 'test', '--project=chromium'];
    // Narrow an isolated Global Grid Dev run to a named regression without
    // skipping database provisioning or disposable runtime cleanup.
    if (suite === 'ticket-os' && process.env.BYL_E2E_TICKET_MAIL === '1') {
        testArgs.push('--grep','R4–R5 authorized conversation');
    }
    if (suite === 'global-grid' && process.env.BYL_E2E_GREP) {
        testArgs.push('--grep', process.env.BYL_E2E_GREP);
        process.stdout.write(`E2E_GREP=${process.env.BYL_E2E_GREP}\n`);
    }
    await runManagedChild(process.execPath, testArgs, {
        env,
        signal: abortController.signal,
        timeout: ['kol-role','kol-smart-local'].includes(suite) ? 360_000 : ['oms-import', 'orders-master', 'global-grid', 'rejection-visual', 'workspace-performance'].includes(suite) ? 360_000 : 120_000,
    });
    if (suite === 'kol-smart-local') {
        await runManagedChild('php', ['tests/e2e/support/verify-kol-smart-local.php'], {env, signal: abortController.signal});
    }
}

async function main() {
    const fixture = process.env.BYL_E2E_LIFECYCLE_FIXTURE;
    try {
        if (fixture) {
            const controlPath = process.env.BYL_E2E_LIFECYCLE_CONTROL_PATH;
            if (!controlPath || !path.isAbsolute(controlPath)) throw new Error('Lifecycle fixture control path is required.');
            await runLifecycleFixture(fixture, controlPath);
        } else {
            await runFoundation();
        }
    } finally {
        if (mailFixture?.pid && mailFixture.exitCode === null && mailFixture.signalCode === null) {
            const exited=once(mailFixture,'exit');
            mailFixture.kill('SIGTERM');
            await exited;
        }
        if (activeRun?.runRoot) {
            await cleanupDisposableRun(activeRun.runRoot);
            process.stdout.write('E2E_CLEANUP=PASS\n');
        }
    }
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    main().catch(() => {
        process.stderr.write('E2E run failed safely; external runtime cleanup was attempted.\n');
        process.exitCode = 1;
    });
}

export { main };
