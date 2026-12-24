const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..');
const read = name => fs.readFileSync(path.join(root, name), 'utf8');

test('workspace cache lists existing files and matches versioned assets', () => {
    const shell = read('bill/sw.js').split('const SHELL_ASSETS = [')[1].split('].map')[0];
    const assets = new Set(Array.from(shell.matchAll(/'([^']+)'/g), m => m[1]));
    for (const asset of assets) {
        assert.ok(fs.existsSync(path.join(root, 'bill', asset.split('?')[0])), asset);
    }
    for (const [, asset] of read('billcraft_pro.html').matchAll(/(?:href|src)="bill\/([^"]+\?v=\d+)"/g)) {
        assert.ok(assets.has(asset), asset);
    }
    for (const [, asset] of read('index.html').matchAll(/rel="prefetch" href="bill\/([^"]+)"/g)) {
        assert.ok(assets.has(asset), asset);
    }
    for (const icon of JSON.parse(read('bill/manifest.webmanifest')).icons) {
        assert.ok(fs.existsSync(path.join(root, 'bill', icon.src)), icon.src);
    }
});

test('all entry points share the reduced-motion loader', () => {
    for (const page of ['index.html', 'billcraft_pro.html', 'admin.php']) {
        assert.match(read(page), /href="bill\/loading.css\?v=\d+"/);
        assert.match(read(page), /class="circle-dot-loader[^"]*" aria-hidden="true"/);
    }
    assert.match(read('bill/loading.css'), /prefers-reduced-motion: reduce/);
});
