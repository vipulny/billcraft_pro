const test=require('node:test'), assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs');
const code=fs.readFileSync(require.resolve('../bill/billcraft-agent.js'),'utf8');
const storage=()=>{const data=new Map();return {data,getItem:k=>data.get(k),setItem:(k,v)=>data.set(k,v)}};
const result=keys=>({slices:Object.fromEntries(keys.map(k=>[k,{amount:123456789}]))});
function fixture(read,env={}){
  const app={sessionStorage:storage(),localStorage:storage(),setTimeout,clearTimeout,...env};
  app.window=app;
  vm.runInNewContext(code,app);
  const agent=app.BillCraftReportAgent({read,scope:()=>app.book||'a',live:()=>true,health:()=>({}),learning:()=>true,adaptive:()=>true});
  return {agent,app};
}
test('report queue merges equivalent reads, respects dependencies and stores no amounts',async()=>{
  const seen=[];
  const {agent,app}=fixture(async keys=>{seen.push(keys.join());return result(keys)});
  const a=agent.submit([['pnl','gst'],['counts']]);
  assert.equal(a,agent.submit([['gst','pnl'],['counts']]));
  await a;
  assert.deepEqual(seen,['gst,pnl','counts']);
  assert.equal(agent.status().learned,2);
  for(const store of [app.localStorage,app.sessionStorage])assert(!JSON.stringify([...store.data]).includes('123456789'));
  assert.throws(()=>agent.submit([['save_invoice']]));
});
test('session journal recovers safe work after reload and supports cancellation',async()=>{
  const {agent,app}=fixture(()=>assert.fail());
  agent.pause();
  const old=agent.submit([['pnl']]);
  agent.stop();
  await assert.rejects(old);
  const log=[];
  const other=fixture(async keys=>{log.push(keys.join());return result(keys)},{sessionStorage:app.sessionStorage}).agent;
  other.start();
  assert.equal(other.status().pending,1);
  const cancelled=other.submit([['stock']]);
  assert(other.cancel([['stock']]));
  await assert.rejects(cancelled,/cancelled/);
  const restored=other.submit([['pnl']]);
  other.pause(false);
  await restored;
  assert.deepEqual(log,['pnl']);
});
test('rejects malformed results and unauthorized requests without training or retry',async()=>{
  let n=0;
  const {agent}=fixture(async()=>{if(++n===1)return {};throw Object.assign(Error('denied'),{status:403})});
  await assert.rejects(agent.submit([['gst']]),/Unverified/);
  await assert.rejects(agent.submit([['stock']]),/denied/);
  assert.equal(n,2);
  assert.equal(agent.status().learned,0);
});
test('queued reports prioritize critical work and retry only transient failures',async()=>{
  const log=[];
  const {agent}=fixture(async keys=>{
    log.push(keys.join());
    if(log.length===1) throw Object.assign(Error('busy'),{status:429});
    return result(keys);
  });
  await Promise.all([agent.submit([['gst']],'low'),agent.submit([['counts']],'critical')]);
  assert.deepEqual(log,['counts','counts','gst']);
});
test('workspace change stops dependent reads',async()=>{
  const {agent,app}=fixture(async keys=>{app.book='b';return result(keys)});
  await assert.rejects(agent.submit([['gst'],['stock']]),/workspace/);
  assert.equal(agent.status().learned,0);
});

test('BillCraft commands use one scoped backend report and reject another year',async()=>{
  const app={performance,setTimeout,clearTimeout,clearInterval,sessionStorage:storage(),localStorage:storage(),
    document:{addEventListener(){},getElementById(){}}};
  app.window=app;
  vm.runInNewContext(code,app);
  vm.runInNewContext(fs.readFileSync(require.resolve('../bill/billcraft-micro-ai.js'),'utf8'),app);
  const m=app.BillCraftMCP;
  const ctx={database:'demo',account:'reader',role:'read',authenticated:true,fy:'FY 2026-27'};
  m.setContextProvider(()=>ctx);
  let calls=0;
  m.setTransport(async(action,payload)=>{
    calls++;
    assert.equal(action,'mcp_call');
    assert.equal(payload.tool,'calc.split_summary');
    return {result:{financialYear:calls===1?ctx.fy:'wrong',...result(payload.args.slices)}};
  });
  const run=()=>app.BillCraftMicroAI.executeCommand('calc pnl gst');
  const [one,two]=await Promise.all([run(),run()]);
  assert.equal(calls,1);
  assert.equal(one.data.slices.gst.amount,two.data.slices.gst.amount);
  await assert.rejects(run(),/year mismatch/);
  assert.equal(m.reports.status().pending,0);
});
