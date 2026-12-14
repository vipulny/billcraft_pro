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
  assert.equal(await route('load_page',{collection:'employees'}),'api');
  assert.equal(await route('get_pnl'),'api');
  assert.equal(await route('save_invoice'),'api');
  assert.equal(await route('save_company_module_record',{...supplier,record:{name:'Store',pan:'private'}}),'api');
  const attempts=[];
  await assert.rejects(mcp.dataRequest('save_company_module_record',{...fy,...supplier},async(d,_,r)=>{
    attempts.push(r);throw new TypeError('lost response');
  }));
  assert.deepEqual(attempts,['accounting']);
  ctx.account='other';
  mcp.setMcpConfig({mode:'gradual'});
  assert.equal(await route('load_page',{collection:'customers'}),'api');
  await hint('normal');
  assert.equal(await route('save_company_module_record',supplier),'api');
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
  assert.deepEqual(calls,[false,true,false,false]);
});

test('API overload recovers a preview once, respecting Retry-After and access checks',async()=>{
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
  assert.deepEqual(calls.splice(0),[false,false,false,false]);
  const send=async(d,timeout,route)=>{
    calls.push([d,timeout,route]);return new Response('{}',{status:d?200:503});
  };
  await mcp.dataRequest('calculate_invoice',p,send);
  await mcp.dataRequest('calculate_invoice',p,send);
  assert.deepEqual(calls,[[false,8000,undefined],[true,0,'accounting'],[true,0,'accounting']]);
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
  const db={};
  const transport=async(action,p)=>{
    if(action==='ai_settings_save')Object.assign(db,p.preferences);
    else assert.equal(action,'ai_settings_get');
    return {ok:true,financialYear:p.financialYear,preferences:p.preferences||db};
  };
  const a=setup(),b=setup();
  a.ctx.role=b.ctx.role='admin';
  a.mcp.setTransport(transport);
  const options={businessLearning:false,learning:false,bookLearning:false,chatLearning:false,adaptive:true,prefetch:true};
  await a.browser.BillCraftMicroAI.syncPreferences({options});
  await a.browser.BillCraftMicroAI.syncPreferences({mode:'gradual'});
  b.mcp.setTransport(transport);
  await b.browser.BillCraftMicroAI.syncPreferences();
  assert.equal(b.mcp.getMcpConfig().mode,'gradual');
  assert.deepEqual({...b.browser.BillCraftMicroAI.preferences()},options);
  b.mcp.setTransport(async()=>{b.ctx.account='someone';return {ok:true,financialYear:b.ctx.fy,preferences:db}});
  await assert.rejects(b.browser.BillCraftMicroAI.syncPreferences(),/Workspace changed/);
  assert.equal(b.mcp.getMcpConfig().mode,'assist');
});

test('client accounts cannot open AI diagnostics or sync owner settings',async()=>{
  const {mcp,browser,ctx}=setup();
  const ai=browser.BillCraftMicroAI;
  let calls=0;
  mcp.setTransport(()=>{calls++});
  browser.document.getElementById=()=>{throw Error('Opened settings')};
  for(const role of ['read','read_write']){
    ctx.role=role;
    await ai.openOptimizerModal();
    await ai.setMcpShiftModeUi('gradual');
    await assert.rejects(ai.syncPreferences(),/owner/);
    await assert.rejects(ai.syncPreferences({mode:'gradual'}),/owner/);
  }
  assert.equal(calls,0);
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
  browser.BillCraftMicroAI.savePreferences({learning:false,adaptive:true});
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
  assert.deepEqual(calls.splice(0),[false,true,true]);
  ctx.account='another';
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
  assert.deepEqual(calls.splice(0),[false,false,false,true,true]);
  ctx.account='second';mcp.setMcpConfig({mode:'gradual'});
  await read('load_page',{collection:'products'});
  assert.deepEqual(calls.splice(0),[false]);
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
