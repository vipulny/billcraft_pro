<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
?><!doctype html><meta charset="utf-8"><body>RUNNING
<script>
window.confirm = () => true;
let lastBlob = null;
URL.createObjectURL = b => { lastBlob = b; return 'blob:test'; };
URL.revokeObjectURL = () => {};
</script>
<section id="adminAiMindRoot" data-csrf="csrf_token_test">
  <input id="adminBrowserDb" value="billcraft_pro2026">
  <input id="adminBrowserFy" value="FY 2026-27">
  <input id="adminBrowserEmail" value="owner@example.invalid">
  <div id="adminAiBrowserHost"></div>
</section>
<script><?= file_get_contents(__DIR__ . '/../bill/ai-browser-transfer.js') ?></script>
<script>
(async () => {
  const assert = (ok, msg) => { if (!ok) throw Error(msg); };
  await new Promise(r => setTimeout(r, 15));
  const storeKey = () => 'bc.rules.v1.' + JSON.stringify([document.getElementById('adminBrowserDb').value, 'FY 2026-27', 'admin', 'owner@example.invalid']);
  localStorage.clear();
  localStorage.setItem(storeKey(), '[["example",5]]');
  localStorage.setItem('session_other', 'keep_untouched');

  const panel = document.getElementById('aiTransfer');
  assert(panel, 'Browser AI transfer panel must mount in Admin AI Mind Hub');
  const [saveBtn] = panel.querySelectorAll('button');
  await saveBtn.onclick();
  assert(lastBlob && JSON.parse(await lastBlob.text()).plain === true, 'Plain JSON browser export failed');

  localStorage.clear();
  localStorage.setItem('session_other', 'keep_untouched');
  document.getElementById('adminBrowserDb').value = 'new_server_db';
  const fileEl = panel.querySelector('input[type="file"]');
  const dt = new DataTransfer();
  dt.items.add(new File([lastBlob], 'BillCraft-browser-FY 2026-27.bclearn'));
  fileEl.files = dt.files;
  await fileEl.onchange();
  assert(localStorage.getItem(storeKey()) === '[["example",5]]', 'Browser AI not restored into new_server_db');
  assert(localStorage.getItem('session_other') === 'keep_untouched', 'Non-AI localStorage key altered');
  localStorage.clear();

  document.body.textContent = 'PASS Admin-only Browser AI backup & restore (plain JSON, zero passphrase, DB scope migration)';
})().catch(e => {
  document.body.textContent = 'FAIL ' + (e && e.stack ? e.stack : e);
});
</script>
</body>
