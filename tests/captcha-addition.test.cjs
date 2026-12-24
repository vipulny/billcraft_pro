const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');

for (const [name, path, after] of [
    ['Portal','../index.html','handlePortalRegister'],
    ['Workspace','../bill/billcraft.js','executeMysqlAccountSubmit']
]) {
    test(name + ' CAPTCHA form submits single and double digit sums', async () => {
        const source = fs.readFileSync(require.resolve(path), 'utf8');
        const handler = 'submit' + name + 'Captcha';
        assert.ok(source.includes('onsubmit="' + handler + '(event)"'));
        const start = source.indexOf('async function ' + handler);
        const end = source.indexOf('async function ' + after, start);
        assert.ok(start >= 0 && end > start);
        const answers = [];
        const input = {focus(){}};
        const state = {active:true, challengeId:'demo',onVerify:data=>answers.push(data.captchaAnswer)};
        const ctx = {
            $:id=>id.endsWith('Input') ? input : null, setButtonBusy(){},
            setWorkspaceCaptchaError(){}, setPortalCaptchaError(){},
            portalCaptchaState:state, workspaceCaptchaState:state
        };
        vm.runInNewContext(source.slice(start,end),ctx);
        for (const value of ['3','14','','9+5','ABC','123']) {
            input.value = value;
            await ctx[handler]({preventDefault(){}});
        }
        assert.deepEqual(answers,['3','14']);
    });
}
