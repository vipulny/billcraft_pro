const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');

for (const [file, scope, prefix] of [
    ['index.html','Portal','portal'],
    ['admin.php','Admin','admin'],
    ['bill/billcraft.js','Workspace','bc']
]) {
    test(scope + ' CAPTCHA rejects stale refreshes and expires the current answer', async () => {
        const source = fs.readFileSync(path.join(__dirname, '..', file),'utf8');
        const name = scope.toLowerCase() + 'CaptchaState';
        const state = {purpose:'test',active:true};
        const nodes = new Map(), requests = [];
        const node = id => {
            if (!nodes.has(id)) nodes.set(id,{focus(){},removeAttribute(key){delete this[key];}});
            return nodes.get(id);
        };
        const fetchQuestion = () => new Promise(resolve => requests.push(resolve));
        let tick;
        const ctx = {
            [name]:state, $:node, document:{getElementById:node},
            portalApi:fetchQuestion, mysqlRequest:fetchQuestion, fetchAdminCaptchaChallenge:fetchQuestion,
            setInterval(fn){tick=fn;return 1;}, clearInterval(){}, setTimeout(){},
            setButtonBusy(btn,busy){btn.disabled=busy;},
            setPortalCaptchaError(){},setWorkspaceCaptchaError(){},setAdminCaptchaAlert(){}
        };
        const refresh = 'refresh'+scope+'Captcha';
        const functions = scope === 'Admin'
            ? ['stopAdminCaptchaTimer','startAdminCaptchaTimer','applyAdminChallengePayload',refresh]
            : ['update'+scope+'CaptchaTimer','apply'+scope+'CaptchaChallenge',refresh];
        const indent = scope === 'Workspace' ? '' : '    ';
        vm.runInNewContext(functions.map(fn => {
            const start = source.indexOf((fn===refresh?'async ':'')+'function '+fn+'(');
            assert.ok(start>=0);
            return source.slice(start,source.indexOf('\n'+indent+'}',start)+indent.length+2);
        }).join('\n'),ctx);
        const old = ctx[refresh](), current = ctx[refresh]();
        const button = node(prefix+'CaptchaSubmitBtn');
        assert.equal(button.disabled,true);
        requests[1]({challengeId:'new',imageDataUrl:'new-image'});
        await current;
        requests[0]({challengeId:'old',imageDataUrl:'old-image'});
        await old;
        assert.equal(state.challengeId,'new');
        assert.equal(node(prefix+'CaptchaImg').src,'new-image');
        assert.equal(button.disabled,false);
        state.expiresAt=Date.now()-1;
        tick();
        assert.equal(button.disabled,true);
        const retry=ctx[refresh]();
        requests[2]({});
        await retry;
        assert.equal(button.disabled,true);
        assert.equal(node(prefix+'CaptchaRefreshBtn').disabled,false);
    });
}
