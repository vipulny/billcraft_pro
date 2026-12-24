const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const source = require('node:fs').readFileSync(require.resolve('../bill/billcraft.js'), 'utf8');
function section(start, end) {
    const a = source.indexOf(start);
    const b = source.indexOf(end, a);
    assert.ok(a >= 0 && b > a);
    return source.slice(a, b);
}

function workspace() {
    const calls = [];
    const timers = [];
    let now = 0;
    const ctx = {
        calls, databaseAuthenticated: true, billCraftLoggingOut: false,
        scope: 'A', page: 'dashboard', window: {},
        sharedMysqlReads: new Set(['load_page']),
        supportNotificationScope: () => ctx.scope, mcpViewKey: () => ctx.page,
        performance: {now: () => now},
        setTimeout(fn, delay) { timers.push(() => { now += delay; fn(); }); return timers.length; },
        tick() { timers.shift()?.(); },
        performMysqlRequest(action, payload, transfer, release) {
            return new Promise((resolve, reject) => calls.push({action, now, resolve, reject, release}));
        }
    };
    vm.runInNewContext(section('function relayWorkspaceAction(', 'async function performMysqlRequest('), ctx);
    return ctx;
}
const drain = () => new Promise(resolve => setImmediate(resolve));

test('API and MCP share two spaced slots, writes bypass them and the current view gets priority', async () => {
    const w = workspace();
    const first = w.sendMysqlRequest('load_page');
    const second = w.sendMysqlRequest('mcp_batch');
    const old = w.sendMysqlRequest('get_payroll_summary');
    assert.equal(w.calls.length, 1);
    w.tick();
    assert.equal(w.calls[1].now, 60);
    w.page = 'expenses';
    const current = w.sendMysqlRequest('get_expense_summary');
    const write = w.sendMysqlRequest('save_invoice');
    assert.equal(w.calls[2].action, 'save_invoice');
    w.calls[2].resolve();
    w.calls[0].reject(Error('timeout'));
    await assert.rejects(first, /timeout/);
    w.tick();
    assert.equal(w.calls[3].action, 'get_expense_summary');
    w.calls[1].resolve();
    await drain();
    w.tick();
    assert.equal(w.calls[4].action, 'get_payroll_summary');
    w.calls[3].resolve();
    w.calls[4].resolve();
    await Promise.all([second, old, current, write]);
});

test('queued reads cannot cross workspace changes and early retry release is idempotent', async () => {
    const w = workspace();
    const first = w.sendMysqlRequest('mcp_call');
    const stale = w.sendMysqlRequest('load_page');
    w.scope = 'B';
    w.calls[0].release();
    w.calls[0].resolve();
    w.tick();
    await assert.rejects(stale, /Workspace changed/);
    await first;
    assert.equal(w.calls.length, 1);
    assert.equal(vm.runInContext('runningWorkspaceReads', w), 0);
});

test('sidebar paints immediately and only renders the last of several rapid selections', () => {
    const main = {};
    const frames = new Map();
    const rendered = [];
    let id = 0;
    const w = {
        page: 'dashboard', pages: [['reports', '', 'Reports'], ['assets', '', 'Assets']],
        window: {innerWidth: 1200, scrollTo() {}}, billCraftLoggingOut: false,
        drawNav() {}, render() { rendered.push(w.page); }, refreshTdsOptionsForPage() {},
        $: () => main, head: String, esc: String, loadingPlaceholder: String,
        requestAnimationFrame(fn) { frames.set(++id, fn); return id; },
        cancelAnimationFrame(key) { frames.delete(key); }
    };
    const tick = () => { const batch = [...frames.values()]; frames.clear(); batch.forEach(fn => fn()); };
    vm.runInNewContext(section('let navigationFrame =', 'function openBankPassbookFromDashboard'), w);
    w.go('reports', true);
    assert.match(main.innerHTML, /Loading Reports/);
    w.go('assets', true);
    assert.match(main.innerHTML, /Loading Assets/);
    assert.deepEqual(rendered, []);
    tick();
    assert.deepEqual(rendered, ['assets']);
});

test('supplier rows remain available while ledger totals load or fail', () => {
    const w = {window: {}, supplierActiveTab: 'directory', databaseAuthenticated: true,
        fetchServerData() {}, loadingPlaceholder: String, companyModulePage: () => 'Directory rows',
        summaryFailure: () => 'Retry'};
    vm.runInNewContext(section('function suppliersPage()', 'function purchasesPage()'), w);
    assert.match(w.suppliersPage(), /Supplier ledger…Directory rows/);
    w.window.serverSuppliersError = 'timeout';
    assert.match(w.suppliersPage(), /RetryDirectory rows/);
});

test('Accounting joins a pending preview and only updates the visible report', async () => {
    const calls = [];
    const paints = [];
    const w = {
        page: 'accounting', databaseAuthenticated: true, activeFY: 'FY 2026-27',
        getActiveFY: () => w.activeFY, serverDataGeneration: () => 1,
        databaseRequest(action) {
            return new Promise(resolve => calls.push({action, resolve}));
        },
        window: {
            accountingActiveTab: 'daybook',
            refreshAccountingReport() { paints.push(this.accountingActiveTab); return true; }
        },
        schedulePanelRender() { assert.fail('Unexpected full redraw'); }
    };
    vm.runInNewContext(section('function usesSummary(', 'let pendingPanelFrame') +
        section('async function fetchServerData(', 'function loadingPlaceholder('), w);
    const preview = w.fetchServerData('get_tally_trial_balance', 'serverTallyTrialBalance', null, {}, true);
    w.window.accountingActiveTab = 'trialbalance';
    await w.fetchServerData('get_tally_trial_balance', 'serverTallyTrialBalance', 'accounting', {});
    assert.equal(calls.length, 1);
    calls[0].resolve({ok: true, trialBalance: {groups: []}});
    await preview;
    assert.deepEqual(paints, ['trialbalance']);
    const later = w.fetchServerData('get_tally_ratio_analysis', 'serverTallyRatios', 'accounting', {});
    calls[1].resolve({ok: true, ratios: {}});
    await later;
    assert.deepEqual(paints, ['trialbalance']);
    assert.ok(w.window.serverTallyRatios.ok);
});

test('Aging reuses both party lists on page one and resets later pages', () => {
    const tax = require('node:fs').readFileSync(require.resolve('../bill/billcraft-tax.js'), 'utf8');
    let invalidations = 0;
    const w = {
        window: {accountingAgingPage: 1, refreshAccountingReport: () => true},
        invalidateAccountingAging() { invalidations++; }
    };
    vm.runInNewContext(tax.slice(tax.indexOf('window.setAccountingAgingType ='), tax.indexOf('window.setDayBookPage =')), w);
    w.window.setAccountingAgingType('creditors');
    assert.equal(invalidations, 0);
    w.window.accountingAgingPage = 3;
    w.window.setAccountingAgingType('debtors');
    assert.equal(invalidations, 1);
    assert.equal(w.window.accountingAgingPage, 1);
});

test('login ignores legacy AI import flags and drops stale admin preferences', async () => {
    const calls = [];
    let finishImport;
    const noop = () => {};
    const ctx = {
        window: {BillCraftMicroAI: {syncPreferences: () => { calls.push('preferences'); return new Promise(resolve => { finishImport = resolve; }); }}},
        document: {getElementById: () => null},
        workspaceReadEpoch:0, getActiveFY:()=>ctx.activeFY, blank: () => ({settings: {}}), mysqlDatabases: ['billcraft_pro'],
        page: 'dashboard', billCraftLoggingOut: false, mysqlDisconnectInProgress: false,
        supportNotificationScope: () => ctx.mysqlDatabaseName, resetLiveSyncScope: noop,
        updateUserRoleUI: noop, updateDatabaseGateControls: noop, invalidateServerWorkspaceCaches: noop,
        initializeSyncSnapshot: noop, syncMicroChatScope: noop, updateFolderSetupProgress: noop,
        updateFileStatusUI: noop, refreshDashboardCards: noop, render: () => calls.push('render'),
        sendMysqlRequest(action, payload) {
            calls.push([action, payload.targetDatabase]);
            return new Promise(resolve => { finishImport = resolve; });
        },
        migrateSearchIndexInBackground: () => calls.push('search')
    };
    vm.runInNewContext(section('async function finishDatabaseConnection', 'async function openLinkedWorkspace'), ctx);
    const ready = ctx.finishDatabaseConnection({
        database: 'billcraft_pro', role: 'admin', authenticated: true, aiBootstrapPending: true
    }, 'FY 2026-27').then(() => calls.push('ready'));
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(ctx.filesReady, true);
    assert.deepEqual(calls, ['render', 'ready', 'preferences', 'search']);
    ctx.mysqlDatabaseName = 'billcraft_pro_other';
    finishImport({ok: true});
    await ready;
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(calls.length, 4);
});

test('only a complete empty dashboard for this year skips dashboard reads', async () => {
    const noop = () => {};
    const fy = 'FY 2026-27', reads = [];
    const ctx = {
        window: {}, document: {getElementById: () => null}, blank: () => ({settings:{}}),
        workspaceReadEpoch:0, mysqlDatabases: ['billcraft_pro'], page:'dashboard', dashboardTrendCache:new Map(),
        supportNotificationScope: noop, resetLiveSyncScope: noop, updateUserRoleUI:noop,
        updateDatabaseGateControls:noop, invalidateServerWorkspaceCaches:noop,
        initializeSyncSnapshot:noop, syncMicroChatScope:noop, updateFolderSetupProgress:noop,
        updateFileStatusUI:noop, render:noop, refreshDashboardCards: () => reads.push('cards')
    };
    vm.runInNewContext(section('async function finishDatabaseConnection', 'async function startWorkspaceExtras'), ctx);
    ctx.startWorkspaceExtras = noop;
    const result = {database:'billcraft_pro', financialYear:fy, authenticated:true, role:'admin'};
    const emptyDashboard = {cards:{todaySales:0}, chart:{range:'fy',points:Array(12).fill({sales:0})}};
    await ctx.finishDatabaseConnection(result, fy);
    await ctx.finishDatabaseConnection({...result, emptyDashboard}, 'FY 2025-26');
    await ctx.finishDatabaseConnection({...result, emptyDashboard:{cards:{}}}, fy);
    assert.equal(reads.length, 3);
    await ctx.finishDatabaseConnection({...result, emptyDashboard}, fy);
    assert.equal(reads.length, 3);
    assert.equal(ctx.dashboardCards, emptyDashboard.cards);
    assert.equal(ctx.dashboardTrendCache.get(fy+'::fy'), emptyDashboard.chart);
});

test('workspace launch uses verified routing without creating or probing other books', async () => {
    const database = 'billcraft_pro_test', fy = 'FY 2026-27';
    const thinBootstrap = {ok:true,authenticated:true,database,financialYear:fy};
    for (const [data, expected] of [
        [{hostConnected:true}, 'index.html#database-setup'],
        [{hostConnected:true,defaultDatabaseInfo:{database,accountExists:true,authenticated:false}}, 'login'],
        [{hostConnected:true,defaultDatabaseInfo:{database,authenticated:true,financialYear:fy,thinBootstrap}}, 'dashboard'],
        [{remembered:true,database,thinBootstrap}, 'dashboard'],
        [{portalRequired:true}, 'portal']
    ]) {
        const calls = [], noop = () => {};
        const ctx = {
            window:{__bcEarlyResumePromise:{fy,promise:Promise.resolve({data})},location:{replace:url=>calls.push(url)}},
            defaultFYClean:()=>fy.slice(3), validWorkspaceName:name=>name===database,
            $:()=>({classList:{add:noop,remove:noop}}),updateFileStatusUI:noop,
            setMysqlProfileDetailsVisible:noop, updateMysqlConnectionLaunchState:noop,
            mysqlContinueInProgress:false,mysqlAutomaticSetupInProgress:false,mysqlDisconnectInProgress:false,
            updateMysqlAccountPage:()=>calls.push('login'),resetWsLoginForm:noop,
            finishDatabaseConnection(result){assert.equal(result,thinBootstrap);calls.push('dashboard')},
            mysqlRequest(action){throw Error(action)},showWorkspaceRetry(message){throw Error(message)}
        };
        vm.runInNewContext(section('async function restoreRememberedBillCraftAccount','function showWorkspaceRetry')+
            section('async function openLinkedWorkspace','function toggleWorkspacePw'),ctx);
        if(await ctx.restoreRememberedBillCraftAccount()==='portal_required') calls.push('portal');
        assert.deepEqual(calls,[expected]);
    }
});

test('entry snapshots retain type changes, removals and edits made during a save', () => {
    const ctx = {};
    vm.runInNewContext('const lastSyncedRecords=new Map(), deltaTree=new Map();'+
        section('const BILLCRAFT_ALL_COLLECTIONS', 'async function persistDatabase'), ctx);
    const item = {id:'1', name:'Test', amount:0, enabled:false, extra:{n:1}, memo:'remove'};
    const db = {customers:[item]};
    ctx.initializeSyncSnapshot(db);
    assert.equal(ctx.computeDeltaTree(db).length, 0);
    item.amount='0';
    item.enabled='false';
    item.extra.n=2;
    delete item.memo;
    const [pending]=ctx.computeDeltaTree(db);
    assert.deepEqual(JSON.parse(JSON.stringify(pending.record)), {amount:'0',enabled:'false',extra:{n:2}});
    assert.deepEqual([...pending.removeFields], ['memo']);
    item.extra.n=3;
    ctx.computeDeltaTree(db);
    assert.equal(pending.record.extra.n, 2);
    ctx.commitSyncedDelta(pending);
    const [next]=ctx.computeDeltaTree(db);
    assert.deepEqual(JSON.parse(JSON.stringify(next.record)), {extra:{n:3}});
    ctx.commitSyncedDelta(next);
    assert.equal(ctx.computeDeltaTree(db).length,0);
});

test('healthy visible reads share the first slot in time, respecting concurrency and slow budgets', async () => {
    for (const risk of [0, 0.8]) {
        const w = workspace();
        w.window.BillCraftMCP = {adaptiveBudget: () => ({workspaceReads:{limit:2, slowRisk:risk}})};
        const reads = Array.from({length:3}, () => w.sendMysqlRequest('load_page'));
        assert.equal(w.calls.length, risk ? 1 : 2);
        w.tick();
        assert.equal(w.calls[1].now, risk ? 60 : 0);
        assert.equal(w.calls.length, 2);
        w.calls[0].resolve();
        await drain();
        w.tick();
        w.calls[1].resolve();
        w.calls[2].resolve();
        await Promise.all(reads);
    }
});

test('sidebar groups open without navigation and dispatch only the chosen section', () => {
    for (const width of [390, 1200]) {
        const calls = [];
        const w = {
            page: 'dashboard', supplierActiveTab: 'directory', window: {innerWidth:width, innerHeight:680},
            document: {createElement: () => ({
                children:[], style:{}, offsetHeight:280, setAttribute(){}, remove(){},
                append(el){this.children.push(el);}
            })},
            $: () => null, go(...args){calls.push(args);}
        };
        vm.runInNewContext(section('const moduleGroups =', 'function drawNav()'), w);
        const counts = {products:2,customers:4,expenses:5,accounting:7,gst:5,compliance:3,reports:6,profit:2,settings:5};
        for (const [key,count] of Object.entries(counts)) {
            const trigger = {dataset:{page:key}, textContent:key, setAttribute(){}, getAttribute(){},
                getBoundingClientRect(){return {top:600};}};
            const group = {firstElementChild:trigger, append(el){this.lastElementChild=el;}, scrollIntoView(){}};
            w.bindSidebarGroup(group);
            if (width > 960) group.onpointerenter({pointerType:'mouse'});
            else trigger.onclick();
            assert.equal(group.lastElementChild.children.length,count);
            assert.equal(calls.length,0);
            w.collapseSidebarGroup();
        }
        for (const [key,label,target,sectionKey] of [
            ['accounting','Balance Sheet','accounting','balancesheet'],
            ['customers','MSME 15/45 Days','suppliers','msme'],
            ['gst','TDS / TCS','gst','tds']
        ]) {
            const group = {firstElementChild:{textContent:key,setAttribute(){},getAttribute(){},
                getBoundingClientRect:()=>({top:600})}, append(el){this.lastElementChild=el;},scrollIntoView(){}};
            w.expandSidebarGroup(group,w.sidebarEntries(key));
            group.lastElementChild.children.find(el=>el.textContent===label).onclick();
            assert.deepEqual(calls.splice(0),[[target,true,sectionKey]]);
        }
    }
});

test('India Compliance requests one section and keeps E-Way paging local', () => {
    const charts = require('node:fs').readFileSync(require.resolve('../bill/billcraft-charts.js'), 'utf8');
    const start = charts.indexOf('window.compliancePage = function');
    const calls = [];
    const ctx = {
        window:{}, db:{settings:{}}, getActiveFY:()=> 'FY 2026-27', databaseAuthenticated:true,
        recordListPagination:new Map([['compliance-eway-invoices',{page:3,pageSize:50}]]),
        head:()=>'', loadingPlaceholder:()=>'', fetchServerData(...args){ calls.push(args); }
    };
    vm.runInNewContext(charts.slice(start,charts.indexOf('\n  };',start)+5),ctx);
    for (const section of ['hsn','eway','hub']) {
        ctx.window.complianceActiveTab = section;
        ctx.window.compliancePage();
    }
    assert.deepEqual(JSON.parse(JSON.stringify(calls)),[
        ['get_compliance_summary','serverHsn','compliance',{section:'hsn'}],
        ['get_compliance_summary','serverEway','compliance',{section:'eway',ewayPage:3,ewayLimit:50}],
        ['get_compliance_summary','serverCompliance','compliance',{section:'hub'}]
    ]);
});

test('queued inactive report is discarded while an explicit export continues', async () => {
    const w = workspace();
    w.page = 'compliance.hsn';
    const running = w.sendMysqlRequest('load_page');
    const old = w.sendMysqlRequest('get_compliance_summary',{section:'hsn'});
    w.page = 'reports.tax';
    const exported = w.sendMysqlRequest('get_pnl',{section:'full'});
    w.tick();
    assert.equal(w.calls[1].action,'get_pnl');
    w.calls[0].resolve();
    await drain();
    w.tick();
    await assert.rejects(old, e => e.panelChanged === true);
    assert.equal(w.calls.length,2);
    w.calls[1].resolve();
    await Promise.all([running,exported]);
});

test('healthy active reports use both slots immediately while saving stays serial', async () => {
    for (const saving of [false, true]) {
        const w = workspace();
        w.window.BillCraftMCP = {adaptiveBudget: () => ({workspaceReads:{
            limit: saving ? 1 : 2, slowRisk: 0, saving
        }})};
        const requests = ['get_expense_summary','load_page'].map(action => w.sendMysqlRequest(action));
        assert.equal(w.calls.length, saving ? 1 : 2);
        w.calls[0].resolve();
        await drain();
        w.tick();
        assert.equal(w.calls[1].now, saving ? 60 : 0);
        w.calls[1].resolve();
        await Promise.all(requests);
    }
});

test('prefetch skips first page, filters, busy and inactive panels and caps depth at one', () => {
    const code = require('node:fs').readFileSync(require.resolve('../bill/billcraft-micro-ai.js'), 'utf8');
    let timer, view = 'gst.notes';
    const calls = [];
    const ctx = {
        cooldown:0, activeWork:0, activeSaves:0, serverBusy:()=>false, document:{hidden:false},
        preferences:()=>({prefetch:true}), getRuntimeContext:()=>({authenticated:true}),
        getPrefetchDepthFor:()=>2, scopeKey:()=>1, BACKGROUND_DELAY_MS:100,
        clearTimeout:()=>{timer=null;}, setTimeout:fn=>timer=fn,
        state:{prefetchTimers:new Map(),prefetchedKeys:new Set(),stats:{prefetchIssued:0}},
        pushLog(){}, recordLearningEvent(){},
        global:{mcpViewKey:()=>view, async fetchServerDomainPage(domain,page){calls.push(page);}}
    };
    vm.runInNewContext(code.slice(code.indexOf('  function schedulePrefetchPage('),code.indexOf('  function loadServerProfile(')),ctx);
    const schedule = (page,search='') => ctx.schedulePrefetchPage('notes',page,10,25,search);
    schedule(1);
    assert.equal(timer,null);
    schedule(2,'partial');
    assert.equal(timer,null);
    schedule(2);
    view='gst.tds';
    timer();
    view='gst.notes';
    schedule(2);
    ctx.activeWork=1;
    timer();
    assert.deepEqual(calls,[]);
    ctx.activeWork=0;
    schedule(2);
    timer();
    assert.deepEqual(calls,[3]);
});
