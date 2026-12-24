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

const settings=new WeakMap();
async function loadOptions(ai,mcp,ctx,options){
  settings.set(ctx,options);
  await ai.syncPreferences();
}
function centralSettings(ctx,transport){
  return (action,payload)=>action==='ai_settings_get'
    ? {ok:true,financialYear:ctx.fy,preferences:{options:settings.get(ctx)}}
    : transport(action,payload);
}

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
  mcp.setTransport(centralSettings(ctx,async action=>calls.push(action)));
  await ai.boot(ctx.database,ctx.fy,ctx.role);
  assert.equal(ai.preferences().prefetch,false);
  await loadOptions(ai,mcp,ctx,{learning:false,adaptive:false,prefetch:false});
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
  // Releases ship both training inputs inside the single .bcai archive.
  const bundle=require('node:child_process').execFileSync(process.env.PHP_BINARY || 'php',[
    '-r', `require 'bill/TrainingBundle.php';
      $root=TrainingBundle::workspace($argv[1],$argv[2]);
      echo filesize($root.$argv[1]),"\\n";
      readfile($root.$argv[2]);`,assets.database,assets.text
  ],{cwd:path.join(__dirname,'..'),maxBuffer:6*1024*1024});
  const split=bundle.indexOf(10);
  assert.equal(Number(bundle.subarray(0,split).toString()),10*1024*1024);
  assert.equal(bundle.length-split-1,5*1024*1024);
  const data=bundle.subarray(split+1).toString().trim().split('\n').map(line=>JSON.parse(line));
  assert.equal(new Set(data.map(row=>row.text.toLowerCase())).size,data.length);
  const worker={self:{},performance};
  vm.runInNewContext(source('worker.js'),worker);
  const sample=data.filter(row=>row.split==='test');
  assert.equal(data.length-sample.length,profile.textModel.train);
  assert.equal(sample.length,profile.textModel.heldOut);
  assert.equal(new Set(data.map(row=>row.intent)).size,12);
  assert.equal(sample.filter(row=>worker.classifyIntent(row).intent===row.intent).length,profile.textModel.correct);
  for(const [text,intent] of [['कुल खर्च कितना है','expenses'],['invoice INV-001','invoice'],
      ['invoice ID INV-001 ka payment','invoice'],['बिल आईडी INV-001 का भुगतान','invoice'],
      ['barcode se pen dhundo','search'],['FIFO stock for tea','stock'],['TDS ke baad bakaya','receivables'],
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
  mcp.setTransport(centralSettings(ctx,async(_,payload)=>{
    calls.push(payload);
    return {result:{brain:payload.args.brain,collectionCounts:{products:10}}};
  }));
  await ai.boot(ctx.database,ctx.fy,ctx.role);
  const initial=ai.getProfile().brain.epochs;
  const page=()=>mcp.inbound('load_page',{collection:'products',limit:10},{records:[{name:'Private item'}],total:10},null,1810);
  await page();
  await ai.flushLearningBuffer();
  assert.deepEqual(calls.map(x=>x.tool),['learn.profile','learn.record']);
  assert.equal(calls[1].args.brain.epochs,initial+1);
  assert(!JSON.stringify([calls,...store.values()]).includes('Private item'));
  await loadOptions(ai,mcp,ctx,{learning:false,adaptive:true,prefetch:false});
  await page();
  await ai.flushLearningBuffer();
  assert.equal(calls.length,2);
});

test('workspace corrections are suggestions only and never change local routing',async()=>{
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
  mcp.setTransport(centralSettings(ctx,async(_,payload)=>{
    const q=payload.args.question;
    sent.push(q);
    return {result:payload.args.teach ? {answer:'Review pending',reviewRequested:true,aliasSaved:false}
      : {answer:'unconfirmed',understood:false}};
  }));
  const unknown=await ai.chat('unknown topic');
  for(const q of ['yaad rakho jeb khali = expenses','labh ka matlab profit','याद रखना कमाई = profit']){
    assert.equal((await ai.chat(q)).text,'Review pending');
  }
  await ai.chat('jeb khali');
  assert.equal(sent.at(-1),'jeb khali');
  await ai.chat('mera matlab expenses hai',{unmatched:unknown.unmatched});
  await ai.chat('unknown topic');
  assert.equal(sent.at(-1),'unknown topic');
  assert.equal(ai.learningStats().phrases,0);
  assert(!JSON.stringify([...store.values()]).match(/jeb|khali|कमाई/));
  await loadOptions(ai,mcp,ctx,{learning:false,chatLearning:false,bookLearning:false});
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
  mcp.setMcpConfig({mode:'assist',userSelected:true});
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

test('AI startup retries transient settings reads, never crosses a workspace or retries denial', async()=>{
  const app=fs.readFileSync(path.join(__dirname,'../bill/billcraft.js'),'utf8');
  const calls=[];
  let failure=503;
  const ai={
    async syncPreferences(){calls.push('read');if(failure)throw Object.assign(Error(),{status:failure});},
    async boot(){calls.push('boot');},
    scheduleBookRefresh(){calls.push('books');}
  };
  const ctx={window:{BillCraftMicroAI:ai,currentAccountRole:'admin'},mysqlDatabaseName:'db',
    supportNotificationScope:()=>1,getActiveFY:()=> 'FY',databaseAuthenticated:true,
    mysqlDisconnectInProgress:false,billCraftLoggingOut:false,console:{warn(){}},
    setTimeout(fn){failure=0;fn();}};
  vm.runInNewContext(app.slice(app.indexOf('async function startWorkspaceAI('),app.indexOf('async function startWorkspaceExtras(')),ctx);
  await ctx.startWorkspaceAI('FY',1);
  assert.deepEqual(calls.splice(0),['read','read','boot','books']);
  failure=403;
  await ctx.startWorkspaceAI('FY',1);
  assert.deepEqual(calls.splice(0),['read']);
  failure=503;
  ctx.setTimeout=fn=>{ctx.databaseAuthenticated=false;fn();};
  await ctx.startWorkspaceAI('FY',1);
  assert.deepEqual(calls,['read']);
});

test('owner book learning resumes at idle after a slow profile and honors opt-out',async()=>{
  const calls=[],timers=new Map();
  let now=1000;
  const app={performance,Date:class extends Date {static now(){return now;}},
    document:{hidden:false,addEventListener(){},getElementById(){return null}},
    setTimeout(fn,ms){if(ms===30000){timers.set(fn,fn);return fn;}return setTimeout(fn,ms);},
    clearTimeout(id){if(!timers.delete(id))clearTimeout(id);},clearInterval};
  app.window=app;
  vm.runInNewContext(source('ai.js'),app);
  const {BillCraftMicroAI:ai,BillCraftMCP:mcp}=app;
  const ctx={database:'demo',fy:'FY 2026-27',role:'admin',account:'owner',authenticated:true};
  mcp.setContextProvider(()=>ctx);
  mcp.setTransport(centralSettings(ctx,async(_,p)=>{calls.push(p.tool);return {ok:true,result:{avgMs:1500}};}));
  await ai.boot(ctx.database,ctx.fy,ctx.role);
  assert.equal(mcp.adaptiveBudget().mcpTraining.allowed,false);
  ai.scheduleBookRefresh(ctx.fy);
  ai.scheduleBookRefresh(ctx.fy);
  assert.equal(timers.size,1);
  now+=31000;
  const [run]=timers.keys();timers.clear();
  await run();
  assert.deepEqual(calls,['learn.profile','learn.record']);
  await loadOptions(ai,mcp,ctx,{learning:false,bookLearning:true});
  ai.scheduleBookRefresh(ctx.fy);
  assert.equal(timers.size,0);
});
