const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const source = require('node:fs').readFileSync(require.resolve('../bill/billcraft.js'), 'utf8');
const start = source.indexOf('async function submitMysqlAccount(');
const submit = source.slice(start, source.indexOf('\n}', start) + 2);

async function run(existing, pin, userKey = 'user1') {
    const calls = [];
    const values = { mysqlAccountPin: pin, wsSelectedUserKey: userKey, wsOwnerNameInput: 'Owner' };
    await vm.runInNewContext(submit + '\nsubmitMysqlAccount({ preventDefault() {} })', {
        mysqlAccountStatusKnown: true, mysqlDatabaseName: 'test', mysqlAccountExists: existing,
        $: id => ({ value: values[id] || '', focus() {} }),
        clearAccountLockNotice() {}, msg() {}, setWsUserPickerHint() {},
        openWorkspaceCaptchaModal: action => calls.push(['captcha', action]),
        executeMysqlAccountSubmit: (action, payload) => calls.push([action, payload.userKey, payload.pin])
    });
    return calls;
}

test('workspace PIN submits directly, while owner creation opens CAPTCHA', async () => {
    assert.deepEqual(await run(true, '123456'), [['account_login', 'user1', '123456']]);
    assert.deepEqual(await run(false, '123456'), [['captcha', 'account_create']]);
    assert.deepEqual(await run(true, '123'), []);
    assert.deepEqual(await run(true, '123456', ''), []);
});
