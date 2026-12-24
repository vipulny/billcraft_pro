const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const read = file => fs.readFileSync(path.join(__dirname,'..',file),'utf8');

test('VNGP Pay loads between the QR encoder and app and is cached at the same version',()=>{
  const html=read('billcraft_pro.html');
  const scripts=[...html.matchAll(/<script\b[^>]*\bdefer\s+src="bill\/([^"]+)"/g)].map(m=>m[1]);
  const positions=['qrcode-local.js','vngp-pay.js','billcraft.js'].map(name=>scripts.findIndex(src=>src.split('?')[0]===name));
  assert.ok(positions[0]>=0 && positions[0]<positions[1] && positions[1]<positions[2]);
  assert.ok(read('bill/sw.js').includes("'"+scripts[positions[1]]+"'"));
  assert.match(read('bill/vngp-pay.js'),/global\.VngpPay = api/);
});

test('legacy chat uses local drafts without a provider gate',()=>{
  const api=read('bill/api.php');
  assert.match(api,/\$action === 'ai_chat'[\s\S]*?bcChatReply\(/);
  assert.doesNotMatch(api,/bcAiCallProvider|providerConfigured|providerSetupMessage|ai_key_ciphertext/);
  assert.match(api,/!\$writable && in_array\(\$action, \['ai_action_preview','ai_action_commit'\]/);
});

test('VNGP Pay generates distinct references and passes them to UPI', () => {
  const window = {document:{addEventListener(){}}, crypto:require('node:crypto').webcrypto};
  require('node:vm').runInNewContext(read('bill/vngp-pay.js'), {window});
  const api = window.VngpPay;
  const refs = new Set(Array.from({length:1000}, () => api.generatePaymentRef()));
  assert.equal(refs.size, 1000);
  const [orderId] = refs;
  assert.match(orderId, /^VNGP[A-F0-9]{20}$/);
  const uri = new URL(api.buildUpiUri({vpa:'shop@upi', orderId, amount:12.5}));
  assert.equal(uri.searchParams.get('tr'), orderId);
  assert.equal(uri.searchParams.get('am'), '12.50');
});

test('payment picker fetches one page of open invoices on launch', async () => {
  const src = read('bill/billcraft.js');
  const calls = [], host = {};
  const context = {
    window:{}, activeFY:'2025-26', paymentModalInvoices:new Map(),
    $:id => id === 'sharedModalHost' ? host : null,
    getInvoicePayableMsmeInterest:()=>0, esc:String, money:String,
    invoiceCustomerOutstanding:i=>i.amountDue, msg:assert.fail,
    databaseRequest:async (action,fy,args)=>{
      calls.push([action,args.status,args.page,args.limit]);
      return {ok:true,records:[{id:'1',no:'INV-1',customer:'Test',amountDue:45}],hasNext:true};
    }
  };
  require('node:vm').runInNewContext(src.slice(src.indexOf('function paymentInvoiceOption('),src.indexOf('let paymentSaveInProgress')),context);
  await context.paymentForm();
  assert.deepEqual(calls,[['load_page','Open',1,100]]);
  assert.match(host.innerHTML,/INV-1 · Test · Outstanding: 45/);
  assert.match(host.innerHTML,/Load more invoices/);
});

test('Add Item accepts confirmed stock only for a stock check and still verifies totals', () => {
  const window = {};
  require('node:vm').runInNewContext(read('bill/billcraft-controller.js'), {window,TextEncoder});
  const controller = window.BillCraftController({});
  const verify = (checkStockOnly, response) => controller.verify('calculate_invoice',
    {invoice:{checkStockOnly,items:[{name:'Pen',qty:2}]}},response);
  const confirmed = {ok:true,stockChecked:true};
  verify(true,confirmed);
  for (const result of [{ok:true},{ok:true,stockChecked:false},{ok:false,stockChecked:true}])
    assert.throws(()=>verify(true,result), /inconsistent PHP response/);
  assert.throws(()=>verify(false,confirmed), /inconsistent PHP response/);
});
