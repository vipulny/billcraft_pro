const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
function setup(){
  const storage=new Map();
  const env={performance,setTimeout,clearTimeout,clearInterval,localStorage:{
    getItem:k=>storage.get(k),setItem:(k,v)=>storage.set(k,v)
  },document:{addEventListener(){},getElementById(){return null}}};
  env.window=env;
  for(const name of ['invoice-seed','invoice-learning','amount-seed','amount-learning']){
    vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../bill/'+name+'.js'),'utf8'),env);
  }
  for(const name of ['business-learning','micro-ai']){
    vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../bill/billcraft-'+name+'.js'),'utf8'),env);
  }
  return {env,storage,brain:env.BillCraftBusinessLearning.create()};
}
test('MCP First uses learned preview and withdraws on a verified one-paise discrepancy',async()=>{
  const {env}=setup(),m=env.BillCraftMCP;
  const fy='FY 2026-27';
  m.setContextProvider(()=>({authenticated:true,role:'admin',account:'A',database:'D',fy}));
  m.setMcpConfig({mode:'mcp_first'});
  const item={qty:3,ret:1,rate:100,disc:10,gst:18};
  assert.equal(m.estimateLine(item),212.4);
  assert.equal(m.estimateLine({qty:15,ret:0,rate:1279.99,disc:10,gst:18}),20390.23);
  const invoice={items:[item],invType:'Tax Invoice'};
  const server=async()=>({ok:true,invoiceMathVerified:true,totals:{lines:[{...item,net:2,taxable:180,tax:32.4,total:212.41}]}});
  await m.relay('invoice','calculate_invoice',{financialYear:fy,invoice},server);
  assert.equal(m.estimateLine(item),null);
});

test('learn return and discount formula, test new examples and withdraw on conflict',()=>{
  const {brain,env,storage}=setup();
  const train=(qty,taxable)=>brain.learn('book','calculate_invoice',
    {invoice:{customer:'PRIVATE',items:[{qty,ret:2,rate:20,disc:10,gst:18}]}},
    {ok:true,totals:{isInter:true,lines:[{taxable}]}},['calculateInvoiceServerPayload']);
  const rule=()=>brain.report('book').find(r=>r.id==='calculate_invoice.input.inter.taxable');
  for(let n=3;n<14;n++) train(n,(n-2)*18);
  assert.equal(rule().status,'supported');
  assert.equal(rule().passed,8);
  assert.match(rule().rule,/disc/);
  brain.flush();
  assert.ok(!JSON.stringify([...storage]).includes('PRIVATE'));
  assert.equal(env.BillCraftBusinessLearning.create().report('book').find(r=>r.id===rule().id).passed,8);
  train(30,18);
  assert.equal(rule().status,'unresolved');
  assert.equal(rule().tests,9);
  assert.equal(brain.report('other').length,0);
  brain.flush();
});
test('relay learns new input rules and actual ordered steps without changing amounts',async()=>{
  const {env}=setup(),m=env.BillCraftMCP;
  m.setContextProvider(()=>({authenticated:true,role:'admin',account:'A',database:'D',fy:'FY 2026-27'}));
  m.setTransport(async()=>({ok:true,financialYear:'FY 2026-27',preferences:{options:{businessLearning:true,learning:false}}}));
  await env.BillCraftMicroAI.syncPreferences();
  assert.equal(m.outbound('price_example',{}).headers['X-BillCraft-Learn'],'business');
  const steps=['loadRecordById','calculateStockValuation','SELECT'];
  for(let qty=2;qty<13;qty++){
    const payload={qty,rate:37};
    const result={ok:true,total:qty*37};
    const out=await m.relay('products','price_example',payload,()=>m.inbound('price_example',payload,result,JSON.stringify({steps})));
    assert.equal(out,result);
  }
  const report=m.businessReport();
  assert.equal(report.find(r=>r.id==='price_example.input.total').rule,'qty × rate');
  const flow=report.find(r=>r.status==='workflow');
  assert.equal(flow.rule,steps.join(' → '));
  assert.equal(flow.passed,10);
  m.setTransport(async()=>({ok:true,financialYear:'FY 2026-27',preferences:{options:{learning:true,bookLearning:false}}}));
  await env.BillCraftMicroAI.syncPreferences();
  assert.equal(m.outbound('price_example',{}).headers['X-BillCraft-Learn'],undefined);
  await m.relay('products','price_example',{qty:80,rate:37},async()=>({ok:true,total:1}));
  assert.deepEqual(m.businessReport(),report);
});

test('trained PF preview requires a matching employee and a server audit after one use',async()=>{
  const {env}=setup(),m=env.BillCraftMCP;
  const fy='FY 2026-27';
  m.setContextProvider(()=>({authenticated:true,role:'admin',account:'A',database:'D',fy}));
  m.setMcpConfig({mode:'mcp_first'});
  let calls=0;
  const preview=(employeeId,rate,error=0)=>{
    const p={financialYear:fy,preview:{employeeId,rate}};
    return m.dispatchCommand('preview_employee_pf',p,()=>m.relay('employees','preview_employee_pf',p,async()=>{
      calls++;
      return m.inbound('preview_employee_pf',p,{ok:true,monthlySalary:18000,rate,contribution:180*rate+error});
    }));
  };
  await preview('a',10);
  const local=await preview('a',12);
  assert.equal(local.localEstimate,true);
  assert.equal(local.contribution,2160);
  await preview('a',8);
  await preview('b',8);
  assert.equal(calls,3);
  await preview('b',9);
  await preview('b',9,.01);
  await preview('b',8);
  assert.equal(calls,5);
});

test('busy MCP earns local PF estimates, audits, withdraws and sends saves only once',async()=>{
  const {env}=setup(),m=env.BillCraftMCP;
  const ctx={authenticated:true,role:'admin',account:'A',database:'D',fy:'FY 2026-27'};
  m.setContextProvider(()=>ctx);
  let calls=0,offset=0;
  m.setMcpConfig({mode:'gradual'});
  const preview=(rate,employeeId='emp')=>{
    const payload={financialYear:ctx.fy,preview:{rate,employeeId}};
    return m.dispatchCommand('preview_employee_pf',payload,()=>m.relay('employees','preview_employee_pf',payload,async()=>{
      calls++;
      return {ok:true,monthlySalary:12345,rate,contribution:Math.round(12345*rate)/100+offset};
    }));
  };
  for(let i=1;i<=8;i++) await preview(i);
  assert.equal(calls,8);
  assert.equal(m.decisionReport().pfReady,true);
  for(let i=9;i<14;i++){
    const result=await preview(i);
    assert.equal(result.localEstimate,true);
    assert.equal(result.contribution,Math.round(12345*i)/100);
  }
  assert.equal(calls,8);
  offset=1;
  assert.equal((await preview(14)).localEstimate,undefined);
  assert.equal(m.decisionReport().pfReady,false);
  assert.equal((await preview(15)).localEstimate,undefined);
  let saves=0;
  await m.dispatchCommand('save_company_module_record',{},async()=>{saves++;return {ok:true};});
  assert.equal(saves,1);
  ctx.account='different';
  assert.equal(m.decisionReport().localPf,0);
  assert.equal((await preview(11)).localEstimate,undefined);
});

test('server pressure reduces concurrency without retrying the failed write',async()=>{
  const {env}=setup(),m=env.BillCraftMCP;
  m.setContextProvider(()=>({authenticated:true,role:'admin',account:'A',database:'D',fy:'FY 2026-27'}));
  let attempts=0;
  await assert.rejects(m.relay('invoice','save_invoice',{},async()=>{
    attempts++;
    throw Object.assign(Error('busy'),{status:503});
  }),/busy/);
  assert.equal(attempts,1);
  assert.equal(m.decisionReport().limit,2);
  assert.equal(m.decisionReport().backoffs,1);
});

test('invoice estimate needs supported rules and never prices FIFO stock',()=>{
  const {brain}=setup();
  const item={qty:20,ret:1,rate:100,disc:10,gst:18};
  assert.equal(brain.lineEstimate('D',item),null);
  for(let qty=2;qty<=12;qty++){
    const taxable=(qty-1)*90,tax=taxable*18/100;
    brain.learn('D','calculate_invoice',{invoice:{items:[{...item,qty}]}},
      {ok:true,totals:{isInter:true,lines:[{taxable,tax,total:taxable+tax}]}},[]);
  }
  assert.equal(brain.lineEstimate('D',item),2017.8);
  assert.equal(brain.lineEstimate('D',{...item,pid:'stock'}),null);
  assert.equal(brain.lineEstimate('D',{...item,qty:-1}),null);
  assert.equal(brain.lineEstimate('other',item),null);
  brain.flush();
});
test('idle learner expands a failed question, checks unseen answers and retires a wrong formula',async()=>{
  const {env,storage}=setup(),m=env.BillCraftMCP,ai=env.BillCraftMicroAI;
  const tasks=[];
  env.requestIdleCallback=f=>tasks.push(f);
  const drain=()=>{while(tasks.length) tasks.shift()()};
  m.setContextProvider(()=>({authenticated:true,role:'admin',account:'A',database:'D',fy:'FY 2026-27'}));
  m.setTransport(async()=>({ok:true,financialYear:'FY 2026-27',preferences:{options:{businessLearning:true,learning:false}}}));
  await ai.syncPreferences();
  const send=async(i,wrong=false)=>{
    const sales=987654+i*23,expenses=39+i*i,paid=17+i;
    const r={ok:true,sales,expenses,paid,profit:wrong?11:sales-expenses-paid};
    await m.relay('reports','get_pnl',{},()=>m.inbound('get_pnl',{},r));
  };
  const rule=()=>m.businessReport().find(r=>r.id.endsWith('.study.profit'));
  await send(1);
  assert.equal(rule(),undefined);
  drain();
  assert.equal(rule().status,'unresolved');
  for(let i=2;i<=10;i++) await send(i);
  drain();
  assert.equal(rule().status,'supported');
  assert.match((await ai.chat('क्या सीखा?')).text,/sales - expenses - paid/);
  await send(10);drain();
  assert.equal(rule().tests,6);
  await send(11,true);drain();
  assert.equal(rule().status,'unresolved');
  await send(12);
  m.setTransport(async()=>({ok:true,financialYear:'FY 2026-27',preferences:{options:{businessLearning:false}}}));
  await ai.syncPreferences();
  drain();
  assert.equal(rule().status,'unresolved');
  assert.ok(!JSON.stringify([...storage]).includes('987677'));
});
test('queued study cannot cross books and only formulas survive a flush',()=>{
  const {env,brain,storage}=setup(),tasks=[];
  env.requestIdleCallback=f=>tasks.push(f);
  const train=key=>brain.learn(key,'get_stock',{}, {ok:true,qty:3,rate:12987,total:38961});
  train('A');
  train('B');
  while(tasks.length) tasks.shift()();
  brain.flush();
  assert.ok(brain.report('B').some(r=>r.id.endsWith('.study.total')));
  assert.ok(!brain.report('A').some(r=>r.id.includes('.study.')));
  assert.doesNotMatch(JSON.stringify([...storage]),/38961|12987/);
});
test('verified column sum reuses unchanged rows and rejects conflicts, stock and stale scopes',()=>{
  const {brain}=setup();
  const item=qty=>({qty,ret:1,rate:100,disc:10,gst:18});
  function teach(n,error=0){
    const items=[item(5),item(n),item(8)];
    const lines=items.map(x=>{
      const taxable=(x.qty-1)*90,tax=taxable*18/100;
      return {...x,taxable,tax,total:taxable+tax};
    });
    const rawTotal=Math.round(lines.reduce((s,x)=>s+x.total,0)*100)/100+error;
    brain.learn('D','calculate_invoice',{invoice:{items,invType:'Tax Invoice',place:'09'}},
      {ok:true,totals:{lines,rawTotal,isInter:true}});
  }
  const estimate=(items,place='09')=>brain.estimateChanges('D',items,place);
  const changed=[item(5),item(21),item(8)];
  teach(10);
  assert.equal(estimate(changed),null);
  for(let i=11;i<=20;i++) teach(i);
  assert.equal(estimate(changed).rawTotal,3292.2);
  assert.equal(estimate(changed).reused,2);
  assert.equal(estimate([item(6),item(21),item(8)]).rawTotal,3398.4);
  assert.equal(estimate(changed.slice(0,2)).rawTotal,2548.8);
  assert.equal(estimate([...changed,item(3)]).rawTotal,3504.6);
  assert.equal(estimate(changed,'07'),null);
  assert.equal(estimate([{...item(5),pid:'fifo'},...changed.slice(1)]),null);
  assert.equal(brain.estimateChanges('other',changed,'09'),null);
  assert.equal(estimate(changed),null);
  teach(22);
  assert.equal(estimate(changed).reused,2);
  teach(23,1);
  teach(24);
  assert.equal(estimate(changed),null);
  brain.flush();
});
test('learns subtotal aggregation from SQL and rejects four-decimal mismatches',()=>{
  const {brain}=setup();
  function teach(n,offset=0){
    return brain.learnParts('D',{collection:'payments',field:'amount'},
      {parts:['12.1000',n+'.0000'],rows:[['payments',(12+n)+'.100'+offset]]});
  }
  for(let n=1;n<=8;n++) assert.equal(teach(n),false);
  assert.equal(teach(9),true);
  assert.equal(teach(10,1),false);
  assert.equal(teach(11),false);
  brain.flush();
});

test('a fresh device gets verified business rules without copying source bills',async()=>{
  const models={};
  async function device(){
    const {env}=setup(),m=env.BillCraftMCP,ai=env.BillCraftMicroAI;
    const fy='FY 2026-27';
    m.setContextProvider(()=>({authenticated:true,role:'admin',account:'owner',database:'books',fy}));
    m.setTransport(async(action,p)=>{
      const memory={models,binding:'books-owner'};
      if(action==='ai_settings_get') return {ok:true,financialYear:fy,memory,preferences:{options:{businessLearning:true,learning:false}}};
      assert.equal(action,'ai_model_sync');
      Object.assign(models,p.models);
      return {ok:true,memory};
    });
    await ai.syncPreferences();
    return {m,ai};
  }
  const {m,ai}=await device();
  for(let qty=2;qty<13;qty++){
    const payload={qty,rate:37,customer:'Private name'};
    await m.relay('products','price_example',payload,()=>m.inbound('price_example',payload,{ok:true,total:qty*37}));
  }
  await ai.flushModels(true);
  assert.ok(models.rules && !models.rules.data.includes('Private name'));
  const next=await device();
  assert.equal(next.m.businessReport().find(r=>r.id==='price_example.input.total').rule,'qty × rate');
});

test('shared PF suggestion cannot resolve ambiguous whole-rupee evidence',()=>{
  const {env}=setup();
  const brain=env.BillCraftBusinessLearning.create(()=>true,()=> 'salary × rate / 100');
  for(let i=1;i<=24;i++)brain.learn('book','preview_employee_pf',{preview:{rate:10}},
    {ok:true,monthlySalary:i*100,rate:10,contribution:i*10});
  assert.equal(brain.pfReady('book'),false);
});
