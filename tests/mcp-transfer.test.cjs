const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
const source = name => fs.readFileSync(path.join(__dirname, '../bill/billcraft-micro-' + name), 'utf8');

function setup() {
  const store = new Map();
  const browser = {performance,setTimeout,clearTimeout,clearInterval,
    document:{addEventListener(){},getElementById(){return null}},
    localStorage:{getItem:key=>store.get(key),setItem:(key,value)=>store.set(key,value)}};
  browser.window = browser;
  vm.runInNewContext(source('ai.js'),browser);
  const mcp = browser.BillCraftMCP;
  const ctx = {authenticated:true,database:'test',fy:'FY 2026-27',account:'user',role:'read'};
  mcp.setContextProvider(()=>ctx);
  return {mcp,ctx,browser,store};
}

test('shared pressure shifts eligible work only, with one attempt per supplier save',async()=>{
  const {mcp,ctx,browser}=setup();
  browser.BillCraftAccounting={calculate_invoice:'calculate',save_company_module_record:'persist',save_invoice:'persist'};
  const fy={financialYear:ctx.fy};
  const hint=level=>mcp.inbound('load_counts',fy,{ok:true},JSON.stringify({load:level,db:ctx.database}),10);
  const route=(action,payload={})=>mcp.dataRequest(action,{...fy,...payload},async(d,_,r)=>({ok:true,path:r||(d?'data':'api')})).then(r=>r.path);
  const supplier={collection:'suppliers',record:{name:'Store',state:'09'}};
  mcp.setMcpConfig({mode:'assist'});
  await hint('busy');
  assert.equal(await route('load_page',{collection:'products'}),'api');
  assert.equal(await route('calculate_invoice'),'api');
  assert.equal(await route('save_company_module_record',supplier),'api');
  mcp.setMcpConfig({mode:'gradual'});
  await hint('saturated');
  assert.equal(await route('load_page',{collection:'products'}),'data');
  assert.equal(await route('calculate_invoice'),'accounting');
  assert.equal(await route('load_page',{collection:'employees'}),'data');
  assert.equal(await route('get_pnl'),'data');
  assert.equal(await route('save_invoice'),'accounting');
  assert.equal(await route('save_company_module_record',{...supplier,record:{name:'Store',pan:'private'}}),'accounting');
  const attempts=[];
  await assert.rejects(mcp.dataRequest('save_company_module_record',{...fy,...supplier},async(d,_,r)=>{
    attempts.push(r);throw new TypeError('lost response');
  }));
  assert.deepEqual(attempts,['accounting']);
  ctx.account='other';
  mcp.setMcpConfig({mode:'gradual'});
  assert.equal(await route('load_page',{collection:'customers'}),'data');
  await hint('normal');
  assert.equal(await route('save_company_module_record',supplier),'accounting');
});

test('slow pending API work shifts eligible requests without repeating a write',async()=>{
  const {mcp,ctx,browser}=setup();
  let now=100,finish;
  browser.Date=class extends Date{static now(){return now}};
  mcp.setMcpConfig({mode:'gradual'});
  const p={financialYear:ctx.fy,collection:'products'};
  const calls=[];
  const write=mcp.dataRequest('save_invoice',p,d=>{
    calls.push(d);return new Promise(resolve=>{finish=resolve});
  });
  now+=1600;
  const send=async d=>{calls.push(d);return {ok:true}};
  await mcp.dataRequest('load_page',p,send);
  await mcp.dataRequest('save_payment',p,send);
  finish({ok:true});await write;
  now+=6000;
  await mcp.dataRequest('load_page',{...p,collection:'customers'},send);
  assert.deepEqual(calls,[false,true,false,true]);
});

test('Gradual recovers an MCP preview once, respecting Retry-After and access checks',async()=>{
  const {mcp,ctx,browser}=setup();
  browser.BillCraftAccounting={calculate_invoice:'calculate'};
  mcp.setMcpConfig({mode:'gradual'});
  const p={financialYear:ctx.fy};
  const calls=[];
  for(const status of [403,428,429,503]){
    await mcp.dataRequest('calculate_invoice',p,async d=>{
      calls.push(d);return new Response('{}',{status,headers:status===503?{'Retry-After':'5'}:{}});
    });
  }
  assert.deepEqual(calls.splice(0),[true,true,true,true]);
  const send=async(d,timeout,route)=>{
    calls.push([d,timeout,route]);return new Response('{}',{status:d?503:200});
  };
  await mcp.dataRequest('calculate_invoice',p,send);
  await mcp.dataRequest('calculate_invoice',p,send);
  assert.deepEqual(calls,[[true,0,'accounting'],[false,undefined,undefined],[false,8000,undefined]]);
});

test('peak routing switches away from a slow MCP and separates large invoices',async()=>{
  const {mcp,ctx,browser}=setup();
  browser.BillCraftAccounting={calculate_invoice:'calculate'};
  let clock=0;
  browser.performance={now:()=>clock};
  mcp.setMcpConfig({mode:'gradual'});
  const p={financialYear:ctx.fy};
  await mcp.inbound('load_counts',p,{ok:true},JSON.stringify({load:'saturated'}),5);
  const calls=[];
  const read=n=>mcp.dataRequest('calculate_invoice',{...p,invoice:{items:Array(n)}},async d=>{
    calls.push(d);clock+=d?450:30;return {ok:true};
  });
  for(let i=0;i<5;i++)await read(2);
  await read(30);
  assert.deepEqual(calls,[true,true,true,false,false,true]);
});

test('failed MCP routes wait longer after repeated outages and allow one recovery probe',async()=>{
  const {mcp,ctx,browser}=setup();
  let now=100,finish;
  browser.Date=class extends Date{static now(){return now}};
  mcp.setMcpConfig({mode:'gradual'});
  const p={financialYear:ctx.fy,collection:'products'};
  const calls=[];
  const read=async hold=>{
    await mcp.inbound('load_counts',p,{ok:true},JSON.stringify({load:'busy'}),5);
    return mcp.dataRequest('load_page',p,async d=>{
      calls.push(d);
      if(hold&&d)await new Promise(resolve=>{finish=resolve});
      return new Response('{}',{status:d?503:200});
    });
  };
  await read();now+=31000;
  const pending=read(true);
  await new Promise(resolve=>setImmediate(resolve));
  await read();finish();await pending;
  now+=31000;await read();
  assert.deepEqual(calls,[true,false,true,false,false,false]);
});

test('saved AI settings restore in a fresh browser and reject stale workspace replies',async()=>{
  const options={businessLearning:false,learning:false,bookLearning:false,chatLearning:false,adaptive:true,prefetch:true};
  const db={mode:'gradual',options};
  const transport=async(action,p)=>{
    assert.equal(action,'ai_settings_get');
    return {ok:true,financialYear:p.financialYear,preferences:db};
  };
  const b=setup();
  b.ctx.role='admin';
  await assert.rejects(b.browser.BillCraftMicroAI.syncPreferences({options}),/admin panel/);
  b.mcp.setTransport(transport);
  await b.browser.BillCraftMicroAI.syncPreferences();
  assert.equal(b.mcp.getMcpConfig().mode,'gradual');
  assert.deepEqual({...b.browser.BillCraftMicroAI.preferences()},options);
  b.mcp.setTransport(async()=>{b.ctx.account='someone';return {ok:true,financialYear:b.ctx.fy,preferences:db}});
  await assert.rejects(b.browser.BillCraftMicroAI.syncPreferences(),/Workspace changed/);
  assert.equal(b.mcp.getMcpConfig().mode,'mcp_first');
});

test('clients read central settings but cannot open diagnostics or edit settings',async()=>{
  const {mcp,browser,ctx}=setup();
  const ai=browser.BillCraftMicroAI;
  assert.equal(ai.openOptimizerModal,undefined);
  mcp.setTransport(async action=>{
    assert.equal(action,'ai_settings_get');
    return {ok:true,financialYear:ctx.fy,preferences:{options:{learning:false}}};
  });
  for(const role of ['read','read_write']){
    ctx.role=role;
    await ai.syncPreferences();
    assert.equal(ai.preferences().learning,false);
    await assert.rejects(ai.syncPreferences({mode:'gradual'}),/admin panel/);
  }
});

test('bounded pages resume after acknowledged tasks and reduce slow batches',async()=>{
  const {mcp}=setup(), sizes=[], received=[];
  mcp.setTransport(async(action,{tasks,boundedReads})=>{
    assert.equal(action,'mcp_batch');
    assert.equal(boundedReads,true);
    sizes.push(tasks.length);
    return {more:tasks.length>2,elapsedMs:3000,results:tasks.slice(0,2).map(t=>({id:t.id,ok:true,result:t.args.key}))};
  });
  const requests=Array.from({length:12},(_,i)=>({key:'k'+i}));
  const {pages}=await mcp.call('db.paginate_batch',{requests},{onChunk:rows=>received.push(...rows.map(r=>r.id))});
  assert.deepEqual(received,requests.map(r=>r.key));
  assert.deepEqual(Object.values(pages),received);
  assert.deepEqual(sizes.slice(0,2),[8,1]);
});

test('writes stay together and scope changes cancel pending slices',async()=>{
  const {mcp,ctx}=setup();
  let calls=0;
  mcp.setTransport(async(_,data)=>{
    calls++;
    ctx.account='other';
    return {results:data.tasks};
  });
  await assert.rejects(mcp.batch(Array(9).fill({tool:'save'})),/independent/);
  await assert.rejects(mcp.batch(Array(9).fill({tool:'db.search'})),/cancelled/);
  assert.equal(calls,1);
});

test('large nested replies round trip and worker failure reuses the same body',async()=>{
  const {mcp,browser}=setup();
  let messages=0;
  browser.Worker=class {
    constructor(){
      this.self={postMessage:data=>{
        messages++;
        const copy=structuredClone(data);
        queueMicrotask(()=>this.onmessage({data:copy}));
      }};
      vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../bill/billcraft-response-worker.js'),'utf8'),{self:this.self});
    }
    postMessage(data){queueMicrotask(()=>this.self.onmessage({data}));}
    terminate(){}
  };
  const raw=JSON.stringify({ok:true,results:[{records:Array.from({length:3000},(_,i)=>({i,items:[1,2],name:'नाम'.repeat(20)}))}]});
  const read=()=>mcp.receive(new Response(raw,{headers:{'X-BillCraft-JSON-Bytes':String(raw.length)}}),'mcp_batch',{},performance.now());
  assert.equal(JSON.stringify(await read()),raw);
  assert.ok(messages>5 && messages<100);
  browser.Worker=class {constructor(){throw Error('blocked');}};
  assert.equal(JSON.stringify(await read()),raw);
});

test('FIFO keeps order and timing learning is isolated from search text',async()=>{
  const {mcp,store,ctx}=setup();
  const ids=Array.from({length:130},(_,i)=>i),sizes=[];
  const {rates}=await mcp.readRates(ids,async block=>{sizes.push(block.length);return {rates:block};},()=>true);
  assert.deepEqual([...rates],ids);
  assert.deepEqual(sizes,[64,64,2]);
  await mcp.receive(Response.json({ok:true}),'search_suggestions',{collection:'products',search:'secret'},performance.now()-2000);
  assert.ok(mcp.suggestionDelay('products',65)>100);
  assert.ok(!JSON.stringify([...store]).includes('secret'));
  ctx.account='other';
  assert.equal(mcp.suggestionDelay('products',65),65);
});

test('burst reads coalesce into mcp_batch in mcp_first mode and fall back cleanly on MCP error', async () => {
  const { mcp, ctx } = setup();
  const calls = [];
  mcp.setMcpConfig({ mode: 'mcp_first', batchBurstThreshold: 2 });
  mcp.setTransport(async (action, data) => {
    calls.push({ action, data });
    if (action === 'mcp_batch') {
      return {
        ok: true,
        results: data.tasks.map(t => ({
          id: t.id,
          ok: true,
          result: t.tool === 'calc.split_summary'
            ? { slices: { counts: { invoices: 10 } } }
            : t.tool === 'db.record'
              ? { collection: t.args.collection, recordId: t.args.recordId, record: { id: t.args.recordId, name: 'Test' } }
              : { collection: t.args.collection, records: [] }
        }))
      };
    }
    throw new Error('MCP down');
  });

  // Fire concurrent burst of read commands
  const [cRes, rRes] = await Promise.all([
    mcp.dispatchCommand('load_counts', {}, async () => ({ ok: true, counts: { fallback: 1 } }), { read: true, scoped: true }),
    mcp.dispatchCommand('load_record', { collection: 'customers', recordId: 'c1' }, async () => ({ ok: true, record: { id: 'c1', fallback: true } }), { read: true, scoped: true })
  ]);

  assert.equal(cRes.counts.invoices, 10);
  assert.equal(rRes.record.id, 'c1');
  assert.equal(calls.length, 1);
  assert.equal(calls[0].action, 'mcp_batch');

  // If MCP transport throws on a single non-burst call, fallback to legacy executor transparently
  mcp.invalidateCache();
  await new Promise(r => setTimeout(r, 1050));
  ctx.database = 'fallback-db'; // MCP preferences are scoped to the selected database.
  mcp.setMcpConfig({ mode: 'mcp_first', batchBurstThreshold: 5 });
  const fallbackRes = await mcp.dispatchCommand('load_counts', {}, async () => ({ ok: true, counts: { legacy: 77 } }), { read: true, scoped: true });
  assert.equal(fallbackRes.counts.legacy, 77);
  assert.ok(mcp.getStats().apiFallbacks >= 1);
});

test('API stays primary and slow decoding changes only its own scoped delivery plan',async()=>{
  const {mcp,ctx,browser,store}=setup();
  mcp.setMcpConfig({mode:'assist',userSelected:true});
  let clock=0;
  browser.performance={now:()=>clock};
  const payload={collection:'products',search:'private phrase'};
  const blob=new Blob([JSON.stringify({ok:true,records:[{name:'x'.repeat(150000)}]})]);
  const response={ok:true,headers:new Headers({'X-BillCraft-JSON-Bytes':String(blob.size)}),
    blob:async()=>{clock+=900;return {size:blob.size,text:async()=>{clock+=50;return blob.text();}};}};
  assert.equal(mcp.getMcpConfig().autoShift,false);
  await mcp.receive(response,'load_page',payload,clock);
  const plan=mcp.deliveryPlan('load_page',payload);
  assert.ok(plan.ms>=24 && plan.ms<=50);
  assert.equal(plan.target,32768);
  assert.equal(mcp.deliveryPlan('load_page',{collection:'customers'}).target,98304);
  assert.ok(!JSON.stringify([...store]).includes('private phrase'));
  ctx.account='other';
  assert.equal(mcp.deliveryPlan('load_page',payload).target,98304);
});

test('large API replies skip synchronous cache clones and shared readers remain isolated',async()=>{
  const {mcp,browser}=setup();
  let clones=0,calls=0;
  browser.structuredClone=value=>{clones++;return structuredClone(value);};
  const raw=JSON.stringify({ok:true,records:[{name:'x'.repeat(300000)}]});
  const read=()=>mcp.dispatchCommand('load_page',{collection:'products'},async()=>{
    calls++;
    return mcp.receive(new Response(raw,{headers:{'Content-Length':String(raw.length)}}),
      'load_page',{collection:'products'},performance.now());
  },{read:true});
  await read();
  assert.equal(clones,0);
  const [first,second]=await Promise.all([read(),read()]);
  first.records[0].name='edited';
  assert.equal(second.records[0].name.length,300000);
  assert.equal(calls,2);
});

test('workspace relay isolates tab costs, checks totals and returns API values unchanged',async()=>{
  const {mcp,ctx,browser}=setup();
  const invoice={customer:'Private Customer',items:[{},{}]};
  const totals={taxable:100,cgst:9,sgst:9,igst:0,gst:18,rawTotal:118,total:118,roundOff:0,lines:[{},{}]};
  const result={ok:true,totals};
  let calls=0;
  const run=()=>mcp.relay('invoice','calculate_invoice',{invoice},async()=>{
    calls++;
    return mcp.inbound('calculate_invoice',{invoice},result,'{"serverMs":110,"sqlMs":84}',170);
  });
  assert.equal(await run(),result);
  totals.total=119;
  assert.equal((await run()).totals.total,119);
  assert.equal(calls,2);
  const sample=mcp.flowReport()[0];
  assert.equal(sample.checks,2);
  assert.equal(sample.mismatches,1);
  assert.equal(sample.sqlMs,84);
  assert.equal(sample.inputs,2);
  assert.ok(!JSON.stringify(sample).includes('Private Customer'));
  const root={querySelectorAll:selector=>({length:selector==='tbody tr'?30:2})};
  for(let i=0;i<3;i++) mcp.noteRender('reports.charts',60,root);
  assert.equal(mcp.viewPlan('reports.charts').pageCap,10);
  assert.equal(mcp.viewPlan('reports.overview').pageCap,50);
  const err=Error('private error');
  await assert.rejects(mcp.relay('invoice','save_invoice',{},async()=>{throw err}),e=>e===err);
  assert.equal(mcp.flowReport()[0].failed,1);
  ctx.account='another';
  assert.equal(mcp.flowReport().length,0);
  mcp.setTransport(async()=>({ok:true,financialYear:ctx.fy,preferences:{options:{learning:false,adaptive:true}}}));
  await browser.BillCraftMicroAI.syncPreferences();
  mcp.noteRender('products',123,root);
  assert.equal(mcp.flowReport().length,0);
});

test('alternate reads learn availability without replaying writes or changing authorization',async()=>{
  const {mcp,ctx}=setup();
  mcp.setMcpConfig({mode:'gradual'});
  const payload={financialYear:ctx.fy,collection:'products',recordId:'p1'};
  const calls=[];
  const outage=async direct=>{calls.push(direct);return new Response('{}',{status:direct?200:503});};
  await mcp.dataRequest('load_record',payload,outage);
  await mcp.dataRequest('load_record',payload,outage);
  assert.deepEqual(calls.splice(0),[true,true]);
  ctx.account='another';
  mcp.setMcpConfig({mode:'assist',userSelected:true});
  await mcp.dataRequest('load_record',payload,async direct=>{calls.push(direct);return new Response('{}',{status:403});});
  assert.deepEqual(calls.splice(0),[false]);
  await mcp.dataRequest('save_invoice',payload,outage);
  assert.deepEqual(calls.splice(0),[false]);
  mcp.setMcpConfig({mode:'mcp_first'});
  await assert.rejects(mcp.dataRequest('ai_action_commit',payload,async direct=>{
    calls.push(direct);throw new TypeError('connection lost');
  }));
  assert.deepEqual(calls,[true]);
});

test('mode controls the HTTP route, including bundles, reports and FY isolation',async()=>{
  const {mcp,ctx,browser}=setup();
  let now=0;
  browser.performance={now:()=>now};
  const calls=[];
  const send=async direct=>{calls.push(direct);now+=direct?15:90;return {ok:true,status:200}};
  const read=(action,args={})=>mcp.dataRequest(action,{financialYear:ctx.fy,...args},send);
  const task={tool:'db.search',args:{collection:'products',query:'soap'}};
  mcp.setMcpConfig({mode:'assist'});
  await read('mcp_call',task);await read('load_page');await read('ai_action_commit');
  assert.deepEqual(calls.splice(0),[false,false,false]);
  mcp.setMcpConfig({mode:'gradual'});
  for(let i=0;i<5;i++)await read('load_page',{collection:'products'});
  assert.deepEqual(calls.splice(0),[true,true,true,true,true]);
  ctx.account='second';mcp.setMcpConfig({mode:'gradual'});
  await read('load_page',{collection:'products'});
  assert.deepEqual(calls.splice(0),[true]);
  mcp.setMcpConfig({mode:'mcp_first'});
  await read('mcp_call',task);await read('mcp_batch',{tasks:[task]});await read('get_pnl');
  await read('load_page',{financialYear:'other'});await read('save_invoice');
  await read('mcp_batch',{tasks:[task,{tool:'learn.record',args:{}}]});
  assert.deepEqual(calls,[true,true,true,false,false,false]);
  calls.length=0;
  for(const status of [403,428,429,503]){
    await mcp.dataRequest('get_gst_summary',{financialYear:ctx.fy},async direct=>{
      calls.push(direct);return new Response('{}',{status});
    });
  }
  assert.deepEqual(calls,[true,true,true,true,false]);
});

test('MCP First uses the accounting contract exactly once, never repeats a failed save',async()=>{
  const {mcp,ctx,browser}=setup();
  vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../bill/mcp-accounting-map.js'),'utf8'),browser);
  const requests=[];
  const data={financialYear:ctx.fy,collection:'invoices',recordId:'inv1'};
  const send=async(d,t,route)=>{requests.push(route);return {ok:true}};
  mcp.setMcpConfig({mode:'mcp_first'});
  for(const action of Object.keys(browser.BillCraftAccounting)){
    await mcp.dataRequest(action,data,send);
    assert.deepEqual(requests.splice(0),['accounting'],action);
  }
  await assert.rejects(mcp.dataRequest('save_invoice',data,async(d,t,route)=>{
    requests.push(route);throw new TypeError('Uncertain commit');
  }));
  assert.deepEqual(requests.splice(0),['accounting']);
  await mcp.dataRequest('save_invoice',{financialYear:'other'},send);
  await mcp.dataRequest('delete_database',data,send);
  mcp.setMcpConfig({mode:'assist'});
  await mcp.dataRequest('save_payment',data,send);
  assert.deepEqual(requests,[undefined,undefined,undefined]);
});

test('chat composes typed plans and sends no SQL or broad query for an incomplete date',async()=>{
  const {mcp,browser}=setup(),plans=[];
  mcp.setTransport(async(action,payload)=>{
    assert.equal(action,'mcp_call');
    assert.equal(payload.tool,'db.report');
    plans.push(JSON.parse(JSON.stringify(payload.args)));
    return {result:{answer:'report',rows:[['A',1]]}};
  });
  const ask=browser.BillCraftMicroAI.chat;
  await ask('Rohit ki monthly sales above 300 from 2026-04-01 to 2026-06-30');
  await ask('top 5 customers by sales from 2026-04-01 to 2026-06-30');
  await ask('compare sales 2026-04 vs 2026-05');
  await ask('average expenses by category');
  await ask('sales from 2026-04-01');
  assert.equal(plans.length,4);
  assert.deepEqual(plans[0],{collection:'invoices',where:{customer:'Rohit'},field:'total',metric:'sum',group:'month',above:'300',from:'2026-04-01',to:'2026-06-30'});
  assert.equal(plans[1].group,'customer');
  assert.equal(plans[1].limit,5);
  assert.deepEqual(plans[2].months,['2026-04','2026-05']);
  assert.equal(plans[3].metric,'avg');
  assert.equal(plans[3].group,'category');
});
test('first N totals preserve filters, clarify missing sources and bound row selection',async()=>{
  const {mcp,browser}=setup(),plans=[];
  mcp.setTransport(async(action,payload)=>{
    assert.equal(payload.tool,'db.report');
    plans.push(JSON.parse(JSON.stringify(payload.args)));
    return {result:{answer:'report',rows:[['invoices','5050.0000']]}};
  });
  const ask=browser.BillCraftMicroAI.chat;
  assert.match((await ask('पहले 100 का टोटल')).text,/किसका/);
  await ask('Rohit ki sales from 2026-04-01 to 2026-06-30');
  await ask('uske se pahale 100 ko total nikal kar de do');
  assert.equal(plans[1].first,100);
  assert.equal(plans[1].where.customer,'Rohit');
  assert.equal(plans[1].to,'2026-06-30');
  await ask('पहले १०० बिल का टोटल');
  assert.deepEqual(plans[2],{first:100,collection:'invoices',field:'total',metric:'sum'});
  await ask('sum of first 30 expenses');
  assert.equal(plans[3].field,'amount');
  await ask('first 10001 invoices total');
  await ask('first 0 sales total');
  assert.equal(plans.length,4);
});

test('legacy chat aliases cannot override server review on a fresh device',async()=>{
  const models={}, aliases={}, sent=[];
  let profiles=0;
  async function device(){
    const {mcp,browser,ctx}=setup();
    ctx.role='admin';
    mcp.setTransport(async(action,p)=>{
      const memory={binding:'test',models,aliases};
      if(action==='ai_settings_get')return {ok:true,financialYear:ctx.fy,preferences:{options:{learning:true,chatLearning:true}},memory};
      if(action==='ai_model_sync'){
        Object.assign(models,p.models);
        return {ok:true,memory};
      }
      if(p.tool==='learn.profile'){profiles++;return {result:{financialYear:ctx.fy,experienceCount:217}};}
      assert.equal(p.tool,'chat.ask');
      sent.push(p.args.question);
      if(p.args.teach)aliases[p.args.teach.phrase]=p.args.teach.target;
      return {result:{answer:'fresh',aliasSaved:true,verifiedTopic:p.args.question==='tiny purse'?'expenses':undefined}};
    });
    const ai=browser.BillCraftMicroAI;
    await ai.syncPreferences();
    await ai.boot(ctx.database,ctx.fy,ctx.role);
    assert.equal(ai.getProfile().experienceCount,217);
    return ai;
  }
  const first=await device();
  await first.chat('tiny purse');
  await first.chat('remember monthly wallet = expenses');
  await first.flushModels();
  assert.equal(models.phrases,undefined);
  aliases['reserve coins']='profit';
  aliases['reserve joins']='expenses';
  const next=await device();
  assert.equal(profiles,2);
  for(const q of ['tiny purse','monthly walet','reserve loins','pay monthly walletx','monthly walet 100'])await next.chat(q);
  assert.deepEqual(sent.slice(-5),['tiny purse','monthly walet','reserve loins','pay monthly walletx','monthly walet 100']);
  next.resetSession();
});

test('adaptive timings persist without document values and rebase across devices',async()=>{
  const models={};
  async function device(adaptive=true){
    const {mcp,browser,ctx}=setup();
    ctx.role='admin';
    mcp.setTransport(async(action,p)=>{
      const memory={binding:'fixture',models};
      if(action==='ai_settings_get')return {ok:true,financialYear:ctx.fy,preferences:{options:{learning:true,adaptive}},memory};
      if(action==='ai_model_sync'){
        const change=p.models.strategy;
        if(change.base===(models.strategy?.base||''))models.strategy={data:change.data,base:change.base+'x'};
        return {ok:true,memory};
      }
      throw Error(action);
    });
    const ai=browser.BillCraftMicroAI;
    await ai.syncPreferences();
    const render=()=>mcp.noteRender('accounting.private',60,{querySelectorAll:()=>({length:20})});
    return {mcp,ai,ctx,render};
  }
  const a=await device(),b=await device();
  a.render();a.render();a.render();
  await a.mcp.relay('invoice','save_delta',{financialYear:a.ctx.fy,deltas:[{}]},async()=>({ok:true,applied:0}));
  await a.ai.flushModels();
  assert.doesNotMatch(models.strategy.data,/private|save/);
  b.render();
  await b.ai.flushModels();
  await b.ai.flushModels();
  assert.equal(JSON.parse(models.strategy.data).stats['page.accounting'].n,4);
  const c=await device();
  assert.equal(c.mcp.viewPlan('accounting.daybook').pageCap,10);
  c.ctx.fy='FY 2027-28';
  assert.equal(c.mcp.viewPlan('accounting.daybook').pageCap,50);
  assert.equal((await device(false)).mcp.viewPlan('accounting').pageCap,50);
});

test('automatic pacing uses confirmed samples and gives writes priority',async()=>{
  const {mcp,browser,ctx}=setup();
  ctx.role='admin';
  let now=0;
  browser.performance={now:()=>now};
  const ai=browser.BillCraftMicroAI;
  const models={};
  mcp.setTransport(async(action,p)=>{
    if(action==='ai_model_sync')Object.assign(models,p.models);
    return {ok:true,financialYear:ctx.fy,preferences:{options:{learning:true,adaptive:true}},memory:{binding:'fixture',models}};
  });
  await ai.syncPreferences();
  const payload={financialYear:ctx.fy};
  const read=ms=>mcp.relay('dashboard','load_page',payload,async()=>{now+=ms;return {ok:true,records:[]};});
  await read(400);await read(400);
  assert.equal(mcp.workDelay('read',60),60);
  await read(400);
  assert.equal(mcp.workDelay('read',60),120);
  for(let i=0;i<12;i++)await read(1);
  assert.equal(mcp.workDelay('read',60),30);
  for(let i=0;i<3;i++){
    await mcp.relay('invoice','save_invoice',payload,async()=>{
      assert.equal(mcp.adaptiveBudget().mcpTraining.allowed,false);
      assert.equal(mcp.workDelay('read',60),120);
      now+=1100;
      return {ok:true};
    });
    await mcp.relay('invoice','calculate_invoice',payload,async()=>{
      now+=600;
      return {ok:true,totals:{total:1}};
    });
  }
  assert.equal(mcp.workDelay('save',220),396);
  assert.equal(mcp.workDelay('invoice',110),209);
  await ai.flushModels();
});

test('MCP first retries read-only accounting and data requests once, then immediately restores MCP',async()=>{
  const {mcp,ctx,browser}=setup();
  vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../bill/mcp-accounting-map.js'),'utf8'),browser);
  const p={financialYear:ctx.fy};
  for(const [action,args,route] of [
    ['get_pnl',{},'accounting'],['calculate_invoice',{},'accounting'],
    ['search_gst_note_invoices',{},'accounting'],['load_record',{collection:'invoices'},'accounting'],
    ['load_record',{collection:'customers'}],['mcp_call',{tool:'db.report',args:{}}],
    ['mcp_call',{tool:'db.search',args:{}}],['mcp_batch',{tasks:[{tool:'db.record',args:{}}]}],
    ['search_suggestions',{}],['load_counts',{}]
  ]){
    const calls=[];
    const send=async(d,timeout,r)=>{
      calls.push([d,r]);
      if(d)assert.equal(timeout,0);
      return new Response('{}',{status:d?503:200});
    };
    const read=()=>mcp.dataRequest(action,{...p,...args},send);
    assert.ok((await read()).ok);
    assert.ok((await read()).ok);
    assert.deepEqual(calls,[[true,route],[false,undefined],[true,route],[false,undefined]],action);
  }
});

test('MCP first respects access, retry delays and workspace changes and never replays saves',async()=>{
  const {mcp,ctx,browser}=setup();
  browser.BillCraftAccounting={get_pnl:'report',save_invoice:'persist'};
  const p={financialYear:ctx.fy};
  for(const status of [401,403,409,422,428,429,503]){
    const res=await mcp.dataRequest('get_pnl',p,async d=>{
      assert.ok(d);
      return new Response('{}',{status,headers:status===503?{'Retry-After':'3'}:{}});
    });
    assert.equal(res.status,status);
  }
  const calls=[];
  const timeout=async d=>{
    calls.push(d);
    if(d)throw new DOMException('slow','TimeoutError');
    return new Response('{}');
  };
  await assert.rejects(mcp.dataRequest('save_invoice',p,timeout));
  assert.deepEqual(calls.splice(0),[true]);
  await mcp.dataRequest('get_pnl',p,timeout);
  assert.deepEqual(calls.splice(0),[true,false]);
  ctx.database='other';
  await assert.rejects(mcp.dataRequest('get_pnl',p,async d=>{
    calls.push(d);ctx.database='switched';throw new TypeError('lost');
  }));
  assert.deepEqual(calls,[true]);
});

test('a mapped read has a single API backup even through the HTTP router', async()=>{
  const {mcp,ctx}=setup();
  const calls=[];
  const send=async direct=>{
    calls.push(direct);
    if(direct)throw new TypeError('MCP unavailable');
    return {ok:true,counts:{customers:3}};
  };
  mcp.setTransport((action,payload)=>mcp.dataRequest(action,{...payload},send));
  const p={financialYear:ctx.fy};
  const result=await mcp.dispatchCommand('load_counts',p,backup=>mcp.dataRequest('load_counts',{...p,_forceLegacyApi:backup},send),{read:true,scoped:true});
  assert.equal(result.counts.customers,3);
  assert.deepEqual(calls,[true,false]);
});

test('Observe learns without serving cache, Assist reuses safe API responses',async()=>{
  const {mcp,ctx}=setup();
  const p={financialYear:ctx.fy};
  let calls=0;
  const run=()=>mcp.dispatchCommand('load_counts',p,()=>mcp.dataRequest('load_counts',p,async direct=>{
    assert.equal(direct,false);
    return {ok:true,counts:{customers:++calls}};
  }),{read:true});
  mcp.setMcpConfig({mode:'observe'});
  await run();await run();
  assert.equal(calls,2);
  await mcp.inbound('load_counts',p,{ok:true,counts:{}},'{}',15);
  assert.ok(mcp.getApiTelemetry().observedActions>0);
  mcp.setMcpConfig({mode:'assist'});
  await run();await run();
  assert.equal(calls,3);
});

test('Gradual uses API while MCP lanes stall, MCP First waits and returns immediately after failure',async()=>{
  const {mcp,ctx,browser}=setup();
  let now=100;
  browser.Date=class extends Date{static now(){return now}};
  const p={financialYear:ctx.fy,collection:'products'};
  const calls=[],pending=[];
  const run=()=>mcp.dataRequest('load_page',p,(direct,timeout)=>{
    calls.push(direct);
    if(direct)assert.equal(timeout,0);
    if(direct&&calls.length<=2)return new Promise(resolve=>pending.push(resolve));
    return Promise.resolve({ok:true});
  });
  mcp.setMcpConfig({mode:'gradual'});
  const a=run(),b=run();
  now+=2000;
  await run();
  assert.deepEqual(calls,[true,true,false]);
  mcp.setMcpConfig({mode:'mcp_first'});
  await run();
  now+=12000;
  pending.forEach(resolve=>resolve({ok:true}));
  await Promise.all([a,b]);
  await mcp.dataRequest('load_page',p,async direct=>{
    calls.push(direct);return new Response('{}',{status:direct?503:200});
  });
  await run();
  assert.deepEqual(calls,[true,true,false,true,true,false,true]);
});

test('MCP First accepts a slow success without starting an API request or penalizing the next read',async()=>{
  const {mcp,ctx,browser}=setup();
  browser.BillCraftAccounting={get_pnl:'report',save_invoice:'persist'};
  let clock=0,complete;
  browser.performance={now:()=>clock};
  const calls=[],p={financialYear:ctx.fy};
  mcp.setMcpConfig({mode:'mcp_first'});
  const slow=mcp.dataRequest('get_pnl',p,(direct,limit)=>{
    calls.push([direct,limit]);
    return new Promise(resolve=>{complete=resolve;});
  });
  clock=22000;
  complete({ok:true});
  await slow;
  await mcp.dataRequest('get_pnl',p,async (direct,limit)=>{
    calls.push([direct,limit]);return {ok:true};
  });
  assert.deepEqual(calls,[[true,0],[true,0]]);
  const save=await mcp.dataRequest('save_invoice',p,async direct=>{
    calls.push(direct);return new Response('{}',{status:503});
  });
  assert.equal(save.status,503);
  assert.deepEqual(calls.slice(2),[true]);
});

test('MCP learns page spacing and confirmed saves without counting partial batches',async()=>{
  const {mcp,browser,ctx}=setup();
  ctx.role='admin';
  let now=0;
  browser.performance={now:()=>now};
  mcp.setTransport(async()=>({ok:true,financialYear:ctx.fy,preferences:{options:{learning:true,adaptive:true}},memory:{binding:'fixture',models:{}}}));
  await browser.BillCraftMicroAI.syncPreferences();
  const run=(action,payload,result)=>mcp.relay('customers',action,{financialYear:ctx.fy,...payload},
    async()=>{now+=70;return {ok:true,...result};});
  const task={id:'0',tool:'db.paginate',args:{collection:'customers'}};
  const page={id:'0',ok:true,result:{records:[]}};
  for(let i=0;i<6;i++){
    await run('mcp_batch',{tasks:[task,task]},{results:[page]});
    await run('save_delta',{deltas:[{}]},{applied:0});
  }
  assert.equal(mcp.workDelay('read',60),60);
  assert.equal(mcp.workDelay('save',220),220);
  for(let i=0;i<3;i++){
    await run('mcp_call',task,page);
    await run('mcp_batch',{tasks:[task]},{results:[page]});
  }
  for(let i=0;i<6;i++)await run('save_delta',{deltas:[{}]},{applied:1});
  assert.equal(mcp.workDelay('read',60),30);
  assert.equal(mcp.workDelay('save',220),88);
  await browser.BillCraftMicroAI.flushModels();
});

test('read-only users receive shared timing and page weights on boot without model writes',async()=>{
  const {mcp,browser,ctx}=setup();
  const ai=browser.BillCraftMicroAI, calls=[];
  const shared={strategy:{read:360,'page.invoices':55},brain:{epochs:333,episodesTrained:1100,
    latencyWeights:[0,.1,.1,.1],pagePolicyWeights:[.5,.1,.1,.1]}};
  mcp.setTransport(async action=>{
    calls.push(action);
    return {ok:true,financialYear:ctx.fy,preferences:{options:{learning:true,adaptive:true}},
      memory:{binding:'reader',models:{},shared}};
  });
  await ai.syncPreferences();
  await ai.boot(ctx.database,ctx.fy,'read');
  assert.equal(ai.getProfile().brain.epochs,333);
  assert.equal(mcp.workDelay('read',60),120);
  assert.equal(mcp.viewPlan('invoices').pageCap,10);
  await ai.flushModels();
  assert.deepEqual(calls,['ai_settings_get']);
  ctx.database='other';
  assert.equal(mcp.workDelay('read',60),60);
});

test('same workspace refresh applies newer personal timings and shared weights',async()=>{
  const {mcp,browser,ctx}=setup(),ai=browser.BillCraftMicroAI;
  let epochs=333;
  mcp.setTransport(async()=>({ok:true,financialYear:ctx.fy,preferences:{options:{learning:true,adaptive:true}},
    memory:{binding:'reader',models:{strategy:{base:String(epochs),data:JSON.stringify({
      v:1,stats:{read:{at:Date.now(),ms:epochs===333?400:1,n:6}}})}},
      shared:{brain:{epochs,episodesTrained:1100,latencyWeights:[0,.1,.1,.1],pagePolicyWeights:[.5,.1,.1,.1]}}}}));
  await ai.syncPreferences();
  await ai.boot(ctx.database,ctx.fy,'read');
  assert.equal(mcp.workDelay('read',60),120);
  epochs++;
  await ai.syncPreferences();
  assert.equal(ai.getProfile().brain.epochs,334);
  assert.equal(mcp.workDelay('read',60),30);
});

test('incomplete save acknowledgement keeps unsaved observations through refresh',async()=>{
  const {mcp,browser,ctx}=setup(),ai=browser.BillCraftMicroAI;
  ctx.role='admin';
  let now=0;
  browser.performance={now:()=>now};
  const attempts=[];
  mcp.setTransport(async(action,p)=>{
    let models={};
    if(action==='ai_model_sync'){
      attempts.push(p.models.strategy.data);
      if(attempts.length>1)models=p.models;
    }else if(attempts.length)models.strategy={base:'other',data:'{"v":1,"stats":{}}'};
    return {ok:true,financialYear:ctx.fy,preferences:{options:{learning:true,adaptive:true}},
      memory:{binding:'fixture',models}};
  });
  await ai.syncPreferences();
  for(let i=0;i<3;i++)await mcp.relay('dashboard','load_page',{financialYear:ctx.fy},
    async()=>{now+=400;return {ok:true,records:[]};});
  await ai.flushModels();
  await ai.syncPreferences();
  await ai.flushModels();
  assert.equal(attempts.length,2);
  assert.equal(attempts[1],attempts[0]);
});
