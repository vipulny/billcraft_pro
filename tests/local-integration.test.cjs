const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const read = file => fs.readFileSync(path.join(__dirname,'..',file),'utf8');

test('Youpi loads between the QR encoder and app and is cached at the same version',()=>{
  const html=read('billcraft_pro.html');
  const scripts=[...html.matchAll(/<script defer src="bill\/([^"]+)"/g)].map(m=>m[1]);
  const positions=['qrcode-local.js','youpi-pay.js','billcraft.js'].map(name=>scripts.findIndex(src=>src.split('?')[0]===name));
  assert.ok(positions[0]>=0 && positions[0]<positions[1] && positions[1]<positions[2]);
  assert.ok(read('bill/sw.js').includes("'"+scripts[positions[1]]+"'"));
  assert.match(read('bill/youpi-pay.js'),/global\.Youpi = api/);
});

test('legacy chat uses local drafts without a provider gate',()=>{
  const api=read('bill/api.php');
  assert.match(api,/\$action === 'ai_chat'[\s\S]*?bcChatReply\(/);
  assert.doesNotMatch(api,/bcAiCallProvider|providerConfigured|providerSetupMessage|ai_key_ciphertext/);
  assert.match(api,/!\$writable && in_array\(\$action, \['ai_action_preview','ai_action_commit'\]/);
});
