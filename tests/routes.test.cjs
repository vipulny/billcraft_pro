const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const source = require('node:fs').readFileSync(require.resolve('../bill/routes.js'), 'utf8');

for (const route of ['a', 'w']) {
    test('rotate '+route+' without losing subfolder, filters or fragment', () => {
        const ctx = {URL, URLSearchParams, crypto:require('node:crypto').webcrypto,
            document:{currentScript:{dataset:{route}}},
            location:new URL('https://example.org/server/legacy?tab=contact&page=2#review'),
            history:{replaceState(state,title,href){ctx.location = new URL(href);}}};
        vm.runInNewContext(source, ctx);
        const first = ctx.location.href;
        vm.runInNewContext(source, ctx);
        assert.notEqual(ctx.location.href, first);
        assert.match(ctx.location.pathname, new RegExp('^/server/'+route+'[a-f0-9]{32}$'));
        assert.equal(ctx.location.search, '?tab=contact&page=2');
        assert.equal(ctx.location.hash, '#review');
    });
}

test('legacy admin bookmarks retain filters without server query conditions', () => {
    const location = new URL('https://example.org/server/go.php?r=a'+'1'.repeat(32)+'&tab=security');
    let redirect;
    location.replace = url => { redirect = url; };
    vm.runInNewContext(source, {location, URL, URLSearchParams, crypto:require('node:crypto').webcrypto});
    assert.match(redirect, /^https:\/\/example\.org\/server\/a[a-f0-9]{32}\?tab=security$/);
});
