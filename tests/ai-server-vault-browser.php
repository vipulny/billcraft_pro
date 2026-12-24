<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
?><!doctype html><meta charset="utf-8"><body>RUNNING
<script>
// Verify admin-only AI Mind Hub JS UI (Master Export, Incremental Import w/ XHR % progress, Seed Sync, Browser Transfer)
// and confirm it NEVER renders inside tenant billcraft_pro.html (#microAiBtn).
const calls = [];
const observedPcts = [];
const downloads = [];
window.confirm = () => true;
HTMLAnchorElement.prototype.click = function () { downloads.push(this.download || ''); };
URL.createObjectURL = () => 'blob:mock';
URL.revokeObjectURL = () => {};

window.fetch = async (url, init) => {
  const fd = init.body;
  const action = fd.get('action');
  calls.push({ url, action, headers: init.headers });
  if (action === 'ai_master_status') {
    return new Response(JSON.stringify({
      ok: true,
      status: {
        assetsCount: 73, assetsCompressedBytes: 20500000, experienceCount: 33, liveExperienceCount: 1,
        brainEpochs: 198, digitalSamples: 288, digitalVerified: 56,
        securityEdges: 450, securityAnchors: 60, securitySamples: 0,
        seedExists: true, seedBytes: 20821976, seedModifiedAt: '2026-12-14 18:00:00',
        liveSyncCount: 1, lastLiveSyncAt: '2026-12-14 18:00:00'
      }
    }), { status: 200 });
  }
  if (action === 'ai_master_export') {
    return new Response(new Uint8Array(1024), {
      status: 200,
      headers: new Headers({ 'Content-Disposition': 'attachment; filename="BillCraft-All-AI-Master-20261214.bcai"' })
    });
  }
  if (action === 'ai_master_sync_seed') {
    return new Response(JSON.stringify({ ok: true, message: 'Updated bill/training/pretrained-all-ai.bcai (19.86 MB, 73 assets).' }), { status: 200 });
  }
  if (action === 'ai_master_progress') {
    return new Response(JSON.stringify({ ok: true, progress: { pct: 92, stage: 'Merging new AI experiences...' } }), { status: 200 });
  }
  return new Response(JSON.stringify({ ok: false, error: 'Unexpected ' + action }), { status: 400 });
};

window.XMLHttpRequest = class MockXHR {
  constructor() { this.headers = {}; this.upload = {}; this.status = 200; this.responseText = ''; }
  open() {}
  setRequestHeader(k, v) { this.headers[k] = v; }
  send(fd) {
    const action = fd.get('action');
    calls.push({ action, headers: this.headers });
    Promise.resolve().then(() => {
      if (this.upload.onprogress) {
        this.upload.onprogress({ lengthComputable: true, loaded: 50, total: 100 });
        observedPcts.push(document.getElementById('adminAiStatus')?.textContent || '');
      }
      if (this.upload.onload) this.upload.onload();
      this.status = 200;
      this.responseText = JSON.stringify({
        ok: true,
        message: 'Imported incrementally into Admin DB (1 new assets, 72 unchanged skipped, 1 new experiences added, 32 repeats skipped).'
      });
      if (this.onload) this.onload();
    });
  }
};
</script>
<div id="tenantArea"><button id="microAiBtn"></button><h3 id="microTitle">Micro-AI settings</h3></div>
<section id="adminAiMindRoot" data-csrf="admin_csrf_64chars">
  <span id="statMasterAssets"></span><span id="statMasterExp"></span><span id="statMasterBrain"></span>
  <span id="statMasterSec"></span><span id="statLiveSync"></span><span id="statSeedFile"></span>
  <button type="button" data-admin-ai-btn="export">Export</button>
  <button type="button" data-admin-ai-btn="import">Import</button>
  <button type="button" data-admin-ai-btn="sync-seed">Sync</button>
  <button type="button" data-admin-ai-btn="extract">Extract</button>
  <input type="file" id="adminAiArchiveFile" hidden>
  <progress id="adminAiProgress" max="100" value="0" hidden></progress>
  <p id="adminAiStatus"></p>
  <input id="adminBrowserDb" value="billcraft_pro2026"><input id="adminBrowserFy" value="FY 2026-27"><input id="adminBrowserEmail" value="owner@example.invalid">
  <div id="adminAiBrowserHost"></div>
</section>
<script><?= file_get_contents(__DIR__ . '/../bill/ai-browser-transfer.js') ?></script>
<script>
(async () => {
  const assert = (ok, msg) => { if (!ok) throw Error(msg); };
  async function waitFor(ready) {
    const end = performance.now() + 3000;
    while (!ready() && performance.now() < end) await new Promise(r => setTimeout(r, 15));
  }
  await waitFor(() => document.querySelector('#adminAiBrowserHost #aiTransfer'));

  // Tenant Micro-AI click must NOT inject #aiTransfer or #aiServerVault!
  document.getElementById('microAiBtn').click();
  assert(!document.getElementById('aiServerVault'), 'Tenant UI must not receive #aiServerVault');
  assert(document.getElementById('adminAiBrowserHost').querySelector('#aiTransfer'), 'Admin Browser AI panel must mount inside #adminAiBrowserHost');

  // Test Admin Server AI Export, Incremental Import w/ %, and Seed Sync
  document.querySelector('[data-admin-ai-btn="export"]').click();
  await waitFor(() => downloads.some(d => d.includes('Master')) &&
    !document.querySelector('[data-admin-ai-btn="sync-seed"]').disabled);
  assert(downloads.some(d => d.includes('Master')), 'Master .bcai download missing');

  document.querySelector('[data-admin-ai-btn="sync-seed"]').click();
  await waitFor(() => document.getElementById('adminAiStatus').textContent.includes('pretrained-all-ai.bcai'));
  assert(document.getElementById('adminAiStatus').textContent.includes('pretrained-all-ai.bcai'), 'Seed sync message missing');

  const fileEl = document.getElementById('adminAiArchiveFile');
  const dt = new DataTransfer();
  dt.items.add(new File(['BCAI-PLAIN-2\n'], 'BillCraft-All-AI-Master.bcai'));
  fileEl.files = dt.files;
  fileEl.dispatchEvent(new Event('change'));
  await waitFor(() => document.getElementById('adminAiStatus').textContent.includes('repeats skipped'));

  assert(observedPcts.some(t => t.includes('%')), 'Upload % progress missing');
  assert(document.getElementById('adminAiProgress').value === 100, 'Final 100% progress missing');
  assert(document.getElementById('adminAiStatus').textContent.includes('repeats skipped'), 'Incremental non-repeat summary missing');
  assert(calls.every(c => c.headers['X-Requested-With'] === 'fetch'), 'Ajax header missing');

  document.body.textContent = 'PASS Admin AI Mind Hub UI (admin-only mount, master export, incremental import w/ %, seed sync, browser transfer)';
})().catch(e => {
  document.body.textContent = 'FAIL ' + (e && e.stack ? e.stack : e);
});
</script>
</body>
