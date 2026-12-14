const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
const source = name => fs.readFileSync(path.join(__dirname, '../bill/billcraft-micro-' + name), 'utf8');

test('worker trains only on positive timings and limits slow pages', () => {
  const worker = {self:{}, performance};
  vm.runInNewContext(source('worker.js'), worker);
  const base = JSON.parse(source('pretrained.json')).brain;
  const skipped = worker.onlineTrainStep({observations:[{elapsedMs:0}]});
  assert.equal(skipped.updated,false);
  assert.deepEqual([...skipped.brain.pagePolicyWeights],base.pagePolicyWeights);
  const result = worker.onlineTrainStep({observations:[{collection:'products',elapsedMs:1200,pageSize:25}]});
  assert.equal(result.brain.epochs,base.epochs+1);
  assert.equal(result.brain.episodesTrained,base.episodesTrained+1);
  assert.notDeepEqual([...result.brain.latencyWeights],base.latencyWeights);
  worker.recordObservation({key:'products',elapsedMs:1200});
  assert.equal(worker.analyzeTelemetry({}).recommendedPageSizes.products,10);
});

test('boot is local, preferences are scoped, clients cannot train', async () => {
  const store = new Map(), calls = [];
  const browser = {performance,setTimeout,clearTimeout,clearInterval,
    document:{addEventListener(){},getElementById(){return null}},
    localStorage:{getItem:key=>store.get(key),setItem:(key,value)=>store.set(key,value)}};
  browser.window = browser;
  vm.runInNewContext(source('ai.js'),browser);
  const {BillCraftMicroAI:ai,BillCraftMCP:mcp} = browser;
  const ctx = {authenticated:true,database:'test',fy:'FY 2026-27',account:'user',role:'read'};
  mcp.setContextProvider(()=>ctx);
  mcp.setTransport(async action=>calls.push(action));
  await ai.boot(ctx.database,ctx.fy,ctx.role);
  assert.equal(ai.preferences().prefetch,false);
  ai.savePreferences({learning:false,adaptive:false,prefetch:false});
  assert.equal(ai.preferences().learning,false);
  ctx.account='another';
  assert.equal(ai.preferences().learning,true);
  await assert.rejects(ai.trainOnBaseDatabase(),/owner/);
  assert.deepEqual(calls,[]);
});

test('conversation uses scoped reads, clarifies references and only stages drafts',async()=>{
  const calls=[];
  const browser={performance,setTimeout,clearTimeout,document:{addEventListener(){},getElementById(){return null}}};
  browser.window=browser;
  vm.runInNewContext(source('ai.js'),browser);
  const {BillCraftMicroAI:ai,BillCraftMCP:mcp}=browser;
  const ctx={authenticated:true,database:'test',fy:'FY 2026-27',account:'owner',role:'admin'};
  mcp.setContextProvider(()=>ctx);
  mcp.setTransport(async(action,payload)=>{
    calls.push({action,...payload});
    return {result:{answer:'ok',rows:[['Pen','2']],reasoning:['internal'],records:[{name:'Pen',sale:15}]}};
  });
  const prompt=await ai.chat('es nivoice mai detail batyo');
  assert.equal(prompt.follow,'lookup');
  assert.equal(calls.length,0);
  const detail=await ai.chat('इस बिल की डिटेल बताओ',{openInvoice:'INV-55'});
  assert.equal(detail.text,'ok\nPen — 2');
  assert.equal(calls[0].args.question,'invoice INV-55 details');
  assert.equal(calls[0].financialYear,ctx.fy);
  await ai.chat('Ravi, phone 1234567890',{follow:'customers'});
  assert.equal(calls[1].args.question,'add customer Ravi, phone 1234567890');
  assert.match((await ai.chat('find product Pen')).text,/Sale 15/);
  assert.equal(calls[2].tool,'db.search');
  for(const command of ['heal','train','create bill','add product']) await ai.chat(command);
  assert(calls.every(c=>c.action==='mcp_call' && ['chat.ask','db.search'].includes(c.tool)));
  mcp.setTransport(async()=>{ctx.account='second';return {result:{answer:'previous account'}}});
  await assert.rejects(ai.chat('turnover'),/Workspace changed/);
});

test('chat forwards recent structured context and preserves safe follow-up actions',async()=>{
  const browser={performance,setTimeout,clearTimeout,document:{addEventListener(){},getElementById(){return null}}};
  browser.window=browser;
  vm.runInNewContext(source('ai.js'),browser);
  const {BillCraftMicroAI:ai,BillCraftMCP:mcp}=browser;
  const ctx={authenticated:true,database:'test',fy:'FY 2026-27',account:'owner',role:'admin'};
  mcp.setContextProvider(()=>ctx);
  let request;
  mcp.setTransport(async(action,payload)=>{
    request={action,...payload};
    return {result:{answer:'Review GST balance',verifiedTopic:'gst',actions:[{type:'pay_gst'}]}};
  });
  const reply=await ai.chat('pay',{
    context:{verifiedTopic:'gst'},
    history:[{role:'assistant',content:'GST report',context:{verifiedTopic:'gst'}}]
  });
  assert.equal(request.tool,'chat.ask');
  assert.equal(request.args.context.verifiedTopic,'gst');
  assert.equal(request.args.history.length,1);
  assert.deepEqual(JSON.parse(JSON.stringify(reply.actions)),[{type:'pay_gst'}]);
});

test('shipped model matches both training assets and the held-out intent results',()=>{
  const profile=JSON.parse(source('pretrained.json'));
  const assets=profile.trainedOn;
  const location=name=>path.join(__dirname,'..',name);
  assert.equal(fs.statSync(location(assets.database)).size,10*1024*1024);
  assert.equal(fs.statSync(location(assets.text)).size,5*1024*1024);
  const data=fs.readFileSync(location(assets.text),'utf8').trim().split('\n').map(line=>JSON.parse(line));
  assert.equal(new Set(data.map(row=>row.text.toLowerCase())).size,data.length);
  const worker={self:{},performance};
  vm.runInNewContext(source('worker.js'),worker);
  const sample=data.filter(row=>row.split==='test');
  assert.equal(data.length-sample.length,profile.textModel.train);
  assert.equal(sample.length,profile.textModel.heldOut);
  assert.equal(new Set(data.map(row=>row.intent)).size,12);
  assert.equal(sample.filter(row=>worker.classifyIntent(row).intent===row.intent).length,profile.textModel.correct);
  for(const [text,intent] of [['कुल खर्च कितना है','expenses'],['invoice INV-001','invoice'],
      ['stock ki value','stock'],['add customer Ravi','customerDraft'],['टर्नओवर','sales']]){
    assert.equal(worker.classifyIntent({text}).intent,intent);
  }
});

test('automatic learning persists only timings and honors the switch',async()=>{
  const calls=[],store=new Map();
  class Worker {
    constructor(){
      this.context={performance,self:{postMessage:data=>queueMicrotask(()=>this.onmessage({data:structuredClone(data)}))}};
      vm.runInNewContext(source('worker.js'),this.context);
    }
    postMessage(data){this.context.self.onmessage({data:structuredClone(data)});}
  }
  const app={Worker,performance,setTimeout,clearTimeout,clearInterval,
    document:{hidden:false,addEventListener(){},getElementById(){return null}},
    localStorage:{getItem:key=>store.get(key),setItem:(key,value)=>store.set(key,value)}};
  app.window=app;
  vm.runInNewContext(source('ai.js'),app);
  const {BillCraftMicroAI:ai,BillCraftMCP:mcp}=app;
  const ctx={authenticated:true,database:'demo',fy:'FY 2026-27',role:'admin',account:'owner'};
  mcp.setContextProvider(()=>ctx);
  mcp.setTransport(async(_,payload)=>{
    calls.push(payload);
    return {result:{brain:payload.args.brain,collectionCounts:{products:10}}};
  });
  await ai.boot(ctx.database,ctx.fy,ctx.role);
  const initial=ai.getProfile().brain.epochs;
  const page=()=>mcp.inbound('load_page',{collection:'products',limit:10},{records:[{name:'Private item'}],total:10},null,1810);
  await page();
  await ai.flushLearningBuffer();
  assert.deepEqual(calls.map(x=>x.tool),['learn.profile','learn.record']);
  assert.equal(calls[1].args.brain.epochs,initial+1);
  assert(!JSON.stringify([calls,...store.values()]).includes('Private item'));
  ai.savePreferences({learning:false,adaptive:true,prefetch:false});
  await page();
  await ai.flushLearningBuffer();
  assert.equal(calls.length,2);
});

test('verified chat associations grow, stay scoped, and fetch fresh reports',async()=>{
  const store=new Map(), sent=[];
  const browser={performance,setTimeout,clearTimeout,clearInterval,TextEncoder,
    crypto:require('node:crypto').webcrypto,
    document:{addEventListener(){},getElementById(){return null}},
    localStorage:{getItem:key=>store.get(key),setItem:(key,v)=>store.set(key,v),removeItem:key=>store.delete(key)}};
  browser.window=browser;
  vm.runInNewContext(source('ai.js'),browser);
  const {BillCraftMicroAI:ai,BillCraftMCP:mcp}=browser;
  const ctx={authenticated:true,database:'books',fy:'FY 2026-27',account:'user',role:'admin'};
  mcp.setContextProvider(()=>ctx);
  let amount=12345;
  mcp.setTransport(async(_,payload)=>{
    const q=payload.args.question;
    sent.push(q);
    return {result:q==='expenses'||q==='खर्च बताओ'
      ? {answer:'Current expense '+amount,verifiedTopic:'expenses'}:{answer:'unconfirmed',understood:false}};
  });
  await ai.chat('खर्च बताओ');
  await ai.chat('मुझे खर्च दिखाओ');
  assert.equal(sent.at(-1),'expenses');
  const unknown=await ai.chat('unknown topic');
  await ai.chat('invoice INV-2040');
  assert.equal(ai.learningStats().phrases,1);
  await ai.chat('yaad rakho jeb khali = expenses');
  assert.equal(ai.learningStats().phrases,2);
  assert(!JSON.stringify([...store.values()]).match(/12345|jeb|khali|खर्च|INV-2040/));
  amount=918;
  assert.match((await ai.chat('please show me jeb khali')).text,/918/);
  ctx.account='another';
  assert.equal(ai.learningStats().phrases,0);
  await ai.chat('jeb khali');
  assert.equal(sent.at(-1),'jeb khali');
  ctx.account='user';
  ctx.fy='FY 2025-26';
  assert.equal(ai.learningStats().phrases,0);
  ctx.fy='FY 2026-27';
  await ai.chat('remember erase = delete');
  assert.equal(ai.learningStats().phrases,2);
  await ai.chat('mera matlab expenses hai',{unmatched:unknown.unmatched});
  assert.equal(ai.learningStats().phrases,3);
  assert.match((await ai.chat('unknown topic')).text,/918/);
  ai.savePreferences({learning:false,chatLearning:false,bookLearning:false});
  await ai.chat('jeb khali');
  assert.equal(sent.at(-1),'jeb khali');
  ai.clearPhrases();
  assert.equal(ai.learningStats().phrases,0);
});

test('universal API observation trains readiness, predicts next actions, and shifts eligible reads to MCP with mutation invalidation', async () => {
  const store = new Map(), calls = [], legacyCalls = [];
  class Worker {
    constructor() {
      this.context = { performance, self: { postMessage: data => queueMicrotask(() => this.onmessage({ data: structuredClone(data) })) } };
      vm.runInNewContext(source('worker.js'), this.context);
    }
    postMessage(data) { this.context.self.onmessage({ data: structuredClone(data) }); }
  }
  const app = {
    Worker, performance, setTimeout, clearTimeout, clearInterval,
    document: { hidden: false, addEventListener() {}, getElementById() { return null; } },
    localStorage: { getItem: k => store.get(k), setItem: (k, v) => store.set(k, v), removeItem: k => store.delete(k) }
  };
  app.window = app;
  vm.runInNewContext(source('ai.js'), app);
  const { BillCraftMicroAI: ai, BillCraftMCP: mcp } = app;
  const ctx = { authenticated: true, database: 'demo', fy: 'FY 2026-27', role: 'admin', account: 'owner' };
  mcp.setContextProvider(() => ctx);
  mcp.setTransport(async (action, payload) => {
    calls.push({ action, payload });
    if (action === 'mcp_call' && payload.tool === 'calc.split_summary') {
      return { ok: true, result: { slices: { counts: { invoices: 42, products: 15 } } } };
    }
    if (action === 'mcp_call' && payload.tool === 'db.search') {
      return { ok: true, result: { collection: 'products', records: [{ id: 'p1', name: 'Sample Pen' }] } };
    }
    if (action === 'mcp_call' && payload.tool === 'learn.profile') {
      return { ok: true, result: { brain: { epochs: 172 }, collectionCounts: {} } };
    }
    if (action === 'mcp_call' && payload.tool === 'learn.record') {
      return { ok: true, result: { brain: { epochs: 172 }, apiActions: {} } };
    }
    return { ok: true, result: {} };
  });

  await ai.boot(ctx.database, ctx.fy, ctx.role);

  // Train sequential API patterns without PII leakage
  for (let i = 0; i < 4; i++) {
    await mcp.inbound('load_counts', {}, { ok: true, counts: { invoices: 42 } }, JSON.stringify({ serverMs: 25, sqlMs: 8, queries: 2 }), 30);
    await mcp.inbound('get_pnl', {}, { ok: true, pnl: {} }, JSON.stringify({ serverMs: 45, sqlMs: 12, queries: 4 }), 50);
  }
  const tel = mcp.getApiTelemetry();
  assert.ok(tel.observedActions >= 2);
  const countsMeta = tel.actions.find(a => a.action === 'load_counts');
  assert.ok(countsMeta && countsMeta.readinessScore >= 75);

  const pred = await mcp.predictNextActions('load_counts');
  assert.ok(pred.predictions.some(p => p.action === 'get_pnl' && p.prob >= 0.5));

  assert.equal(mcp.getMcpConfig().mode,'assist');
  assert.equal(mcp.getMcpConfig().autoShift,false);
  mcp.setMcpConfig({mode:'gradual'});
  // Mature 'load_counts' shifts automatically to MCP, then caches repeat reads, and clears on save
  const r1 = await mcp.dispatchCommand('load_counts', {}, async () => {
    legacyCalls.push('load_counts');
    return { ok: true, counts: { invoices: 99 } };
  }, { read: true, scoped: true });
  assert.equal(r1.counts.invoices, 42);
  assert.equal(legacyCalls.length, 0);

  // Second immediate call hits fast MCP read cache
  const r2 = await mcp.dispatchCommand('load_counts', {}, async () => {
    legacyCalls.push('load_counts');
    return { ok: true, counts: { invoices: 99 } };
  }, { read: true, scoped: true });
  assert.equal(r2.counts.invoices, 42);
  assert.ok(mcp.getStats().cacheSaved >= 1);

  // Mutating command invalidates read cache immediately
  await mcp.dispatchCommand('save_invoice', { invoice: { no: 'INV-1' } }, async () => ({ ok: true }), { read: false });
  assert.equal(calls.filter(c => c.payload?.tool === 'calc.split_summary').length, 1);
  await mcp.dispatchCommand('load_counts', {}, async () => ({ ok: true, counts: {} }), { read: true, scoped: true });
  assert.equal(calls.filter(c => c.payload?.tool === 'calc.split_summary').length, 2);

  // Off-thread fast result presentation shaping
  const presented = await mcp.presentResult('invoices', [
    { total: 1000, amountDue: 0, status: 'Paid' },
    { total: 500, amountDue: 500, status: 'Unpaid' }
  ]);
  assert.equal(presented.count, 2);
  assert.equal(presented.amountSum, 1500);
  assert.equal(presented.dueSum, 500);
  assert.equal(presented.settled, 1);
  assert.equal(presented.unpaid, 1);
});

test('invoice follow-ups retain rates, correct mobile and never commit or cross accounts',async()=>{
  const browser={performance,setTimeout,clearTimeout,document:{addEventListener(){},getElementById(){return null}}};
  browser.window=browser;
  vm.runInNewContext(source('ai.js'),browser);
  const {BillCraftMicroAI:ai,BillCraftMCP:mcp}=browser;
  const ctx={authenticated:true,database:'test',fy:'FY 2026-27',account:'owner',role:'admin'};
  mcp.setContextProvider(()=>ctx);
  const queries=[];
  const record={customer:'Rohit',state:'UP',items:[{name:'Oil',qty:'2',rate:'45'}]};
  mcp.setTransport(async(action,{tool,args})=>{
    assert.equal(action,'mcp_call');
    assert.equal(tool,'chat.ask');
    queries.push(args.question);
    return {result:queries.length===1 ? {answer:'mobile?',partial:record,needPhone:true}
      : {answer:'preview',proposal:{collection:'invoices',record:{...record,phone:'+919876543210'}}}};
  });
  const first=await ai.chat('create bill Rohit, Oil *2 @45, state UP, mobile 123');
  const next=await ai.chat('9876543210',first);
  assert.equal(queries[1],'create bill Rohit, Oil *2 @45, state UP, phone 9876543210');
  await ai.chat('Oil ki qty 5 karo',next);
  assert.equal(queries[2],'create bill Rohit, Oil *5 @45, state UP, phone +919876543210');
  await ai.chat('aur Pen *3',next);
  assert.match(queries[3],/Oil \*2 @45.*Pen \*3/);
  await ai.chat('remove Oil',next);
  assert.ok(!queries[4].includes('Oil'));
  assert.equal((await ai.chat('cancel',next)).discard,true);
  ctx.account='different';
  await ai.chat('mobile 9876543210',next);
  assert.equal(queries.at(-1),'mobile 9876543210');
});

function performanceFixture() {
  const app = {performance, setTimeout, clearTimeout, document:{addEventListener(){}, getElementById(){return null}}};
  app.window = app;
  vm.runInNewContext(source('ai.js'), app);
  const mcp = app.BillCraftMCP;
  mcp.setContextProvider(()=>({authenticated:true, database:'demo', fy:'FY 2026-27', account:'owner', role:'admin'}));
  return mcp;
}

test('small calculations and offline fallback match the worker including tax rounding', async()=>{
  const mcp = performanceFixture();
  const worker = {self:{}, performance};
  vm.runInNewContext(source('worker.js'), worker);
  for (const interState of [true,false]) {
    for (const size of [1,16,17,100]) {
      const items = Array.from({length:size}, (_,i)=>({quantity:i%4, price:13.37, disc:i, gstRate:18, cessRate:2}));
      const actual = await mcp.call('calc.lines',{items,interState});
      assert.deepEqual(structuredClone(actual),structuredClone(worker.computeLineItemsSlice(items,interState)));
    }
  }
});

test('a delayed pre-save read cannot join or overwrite a fresh read',async()=>{
  const mcp = performanceFixture();
  let release, calls=0;
  const old = new Promise(resolve=>{release=resolve});
  const read = ()=>mcp.dispatchCommand('load_counts',{},()=>++calls===1 ? old : {ok:true,count:2},{read:true});
  const pending = read();
  await new Promise(resolve=>setImmediate(resolve));
  await mcp.dispatchCommand('save_invoice',{},async()=>({ok:true}));
  const fresh = read();
  await new Promise(resolve=>setImmediate(resolve));
  release({ok:true,count:1});
  await pending;
  assert.equal((await fresh).count,2);
  assert.equal((await read()).count,2);
  assert.equal(calls,2);
});
