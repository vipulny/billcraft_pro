const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const source = require('node:fs').readFileSync(require.resolve('../bill/billcraft.js'), 'utf8');
const code = source.slice(source.indexOf('let workspaceBinding ='), source.indexOf('let clientWorkCutoffTimer'));
const reply = (status, result, key) => ({
    status, ok: status === 200, json: async () => result,
    headers: new Headers(key ? {'X-BillCraft-Session-Key': key, 'X-BillCraft-CSRF-Token': key + '-csrf'} : {})
});
const restored = {ok: true, remembered: true, database: 'books', email: 'owner@example.org', role: 'admin'};

function workspace(transport) {
    const calls = [];
    const storage = new Map([['key', 'old']]);
    const w = {
        calls, storage, performance, AbortController, setTimeout, clearTimeout, DATABASE_API: 'api',
        BILLCRAFT_TAB_SESSION_KEY: 'key', BILLCRAFT_TAB_CSRF_KEY: 'csrf', billCraftCsrfFromStorage: false,
        sessionStorage: {getItem: k => storage.get(k), setItem: (k,v) => storage.set(k,v)},
        databaseAuthenticated: true, databaseConnected: true, mysqlServerConnected: true, filesReady: true,
        billCraftLoggingOut: false, mysqlDisconnectInProgress: false, requireDatabaseSignIn: false,
        mysqlDatabaseName: 'books', supportNotificationScope: () => w.mysqlDatabaseName,
        getActiveFY: () => 'FY 2026-27', workspaceHealth: () => null, commandController: null,
        sharedMysqlReads: new Set(['load_page']), SERVER_MUTATION_ACTIONS: new Set(['save_invoice']),
        ensureBillCraftTabSession: async () => storage.get('key'), showLiveSyncToast() {}, msg() {},
        showWorkspaceSignIn() { w.gate = true; }, endClientWorkSession() { w.ended = true; },
        window: {location: {protocol: 'https:'}, currentAccountEmail: restored.email, currentAccountRole: 'admin',
            billCraftHumanFetch: async (url, init) => {
                const body = JSON.parse(init.body);
                calls.push(body.action);
                return transport(body, init.headers['X-BillCraft-Session-Key']);
            }}
    };
    vm.runInNewContext(code + "\nworkspaceBinding = 'test-tag';", w);
    return w;
}

test('simultaneous expired reads share a single resume and use the rotated tab key', async () => {
    const w = workspace(({action, workspaceBinding}, key) => {
        if (action === 'resume_remembered_account') {
            assert.equal(workspaceBinding, 'test-tag');
            return reply(200, restored, 'renewed');
        }
        return key === 'renewed' ? reply(200, {ok:true}) : reply(401, {}, 'empty');
    });
    const results = await Promise.all(['load_page', 'sync_heartbeat'].map(action => w.performMysqlRequest(action, {})));
    assert.ok(results.every(r => r.ok));
    assert.equal(w.calls.filter(a => a === 'resume_remembered_account').length, 1);
    assert.equal(w.storage.get('key'), 'renewed');
    assert.equal(w.storage.get('csrf'), 'renewed-csrf');
});

test('a failed financial command is never replayed during recovery', async () => {
    const w = workspace(({action}) => action === 'save_invoice' ? reply(401, {}) : reply(200, restored, 'new'));
    await assert.rejects(w.performMysqlRequest('save_invoice', {}), /Check the record/);
    assert.deepEqual(w.calls, ['save_invoice','resume_remembered_account']);
});

test('temporary portal failure leaves the session available for the next heartbeat', async () => {
    let offline = true;
    const w = workspace(({action}, key) => action === 'resume_remembered_account'
        ? offline ? reply(503, {}) : reply(200, restored, 'new')
        : key === 'new' ? reply(200,{ok:true}) : reply(401, {}));
    await assert.rejects(w.performMysqlRequest('sync_heartbeat', {}), {status:503});
    assert.ok(w.databaseAuthenticated);
    offline = false;
    assert.ok((await w.performMysqlRequest('sync_heartbeat', {})).ok);
});

test('manual sign-out and client cutoff cannot trigger automatic login', async () => {
    const w = workspace(() => reply(401, {}));
    w.billCraftLoggingOut = true;
    await assert.rejects(w.performMysqlRequest('account_logout', {}));
    assert.deepEqual(w.calls, ['account_logout']);
    const client = workspace(() => reply(401, {code:'CLIENT_ACCESS_ENDED'}));
    client.window.currentAccountRole = 'read';
    await assert.rejects(client.performMysqlRequest('load_page', {}));
    assert.ok(client.ended);
    assert.deepEqual(client.calls, ['load_page']);
});

test('a changed identity or missing remembered login requires sign-in', async () => {
    for (const data of [{...restored, database:'other'}, {ok:true, remembered:false}]) {
        const w = workspace(({action}) => action === 'load_page' ? reply(401, {}) : reply(200, data));
        await assert.rejects(w.performMysqlRequest('load_page', {}));
        assert.ok(w.gate);
        assert.equal(w.databaseAuthenticated, false);
        assert.equal(w.calls.length, 2);
    }
});

test('MCP recovery retries reads but never replays a mixed batch', () => {
    const w = workspace();
    const task = {tool:'db.paginate'};
    assert.equal(w.retryableWorkspaceRead('mcp_call', task), true);
    assert.equal(w.retryableWorkspaceRead('mcp_batch', {tasks:[task, {tool:'learn.record'}]}), false);
});

test('no Remember me consent means no silent workspace sign-in', async () => {
    const w = workspace(() => reply(401, {}));
    vm.runInContext("workspaceBinding = ''", w);
    await assert.rejects(w.performMysqlRequest('sync_heartbeat', {}));
    assert.ok(w.gate);
    assert.deepEqual(w.calls, ['sync_heartbeat']);
});
