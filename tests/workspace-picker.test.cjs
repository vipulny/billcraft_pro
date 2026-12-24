const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const source = require('node:fs').readFileSync(require.resolve('../bill/billcraft.js'), 'utf8');

test('workspace directory loads once on interaction and filters the latest input', async () => {
    const calls = [];
    const elements = {};
    const ctx = {
        mysqlDatabaseName:'book', document:{addEventListener(){}},
        mysqlRequest: () => new Promise(resolve => calls.push(resolve)),
        esc:String, clearAccountLockNotice(){},
        $:id=>elements[id] ??= {
            value:'', classList:{add(){},remove(){},toggle(){}},
            setAttribute(){},removeAttribute(){},replaceChildren(){this.innerHTML='';},
            querySelectorAll(){return [];},querySelector(){return null;}
        }
    };
    vm.runInNewContext(source.slice(source.indexOf('let wsUsersList'), source.indexOf('function updateMysqlAccountPage')),ctx);
    ctx.resetWsLoginForm();
    assert.equal(calls.length,0);
    ctx.openWsUserDropdown();
    ctx.openWsUserDropdown();
    assert.equal(calls.length,1);
    ctx.onWsUserSearchInput(elements.wsUserSearchInput.value='rA');
    const result = {ok:true,users:['Ram','Ravi','Arav'].map(name=>({name,userKey:name}))};
    calls[0](result);
    await new Promise(resolve=>setImmediate(resolve));
    const list = elements.wsUserDropdownList;
    assert.match(list.innerHTML,/Ravi/);
    assert.doesNotMatch(list.innerHTML,/Arav/);
    ctx.onWsUserSearchInput('av');
    assert.match(list.innerHTML,/No matching/);
    ctx.onWsUserSearchInput('');
    assert.match(list.innerHTML,/Arav/);
    assert.equal(calls.length,1);
    ctx.resetWsLoginForm();
    ctx.openWsUserDropdown();
    ctx.resetWsLoginForm();
    calls[1](result);
    await new Promise(resolve=>setImmediate(resolve));
    assert.equal(vm.runInContext('wsUsersList.length',ctx),0);
});
