<?php
if(PHP_SAPI!=='cli') exit;
$argv=['--fixture'];
ob_start();
require __DIR__.'/digital-mind.php';
$fixture=ob_get_clean();
?><!doctype html><meta charset="utf-8"><body>RUNNING
<?php foreach(['billcraft-mind','billcraft-agent','billcraft-micro-ai'] as $name) echo '<script>'.file_get_contents(__DIR__.'/../bill/'.$name.'.js').'</script>'; ?>
<script>
Object.defineProperty(document,'hidden',{configurable:true,value:false});
(async()=>{
 const fixture=<?=$fixture?>, mind=BillCraftDigitalMind();
 const check=(ok,message)=>{if(!ok)throw Error(message)};
 const close=(x,y)=>Math.abs(x-y)<1e-11;
 const worker=()=>new Function('self',<?=json_encode(file_get_contents(__DIR__.'/../bill/billcraft-micro-worker.js'))?>+
  '\nreturn {calc:computeLineItemsSlice,reuse:()=>previousPreview?.reused};')({});
 const cached=worker();
 const lines=Array.from({length:80},(_,i)=>({quantity:i,price:i+.13,disc:5,gst:18,cess:2}));
 cached.calc(lines,false);
 lines[47].price=234.50;
 check(JSON.stringify(cached.calc(lines,false))===JSON.stringify(worker().calc(lines,false)) && cached.reuse()===79,'Partial line update');
 check(JSON.stringify(cached.calc(lines,true))===JSON.stringify(worker().calc(lines,true)) && cached.reuse()===0,'Tax jurisdiction change');
 mind.load(fixture.profile);
 const model=fixture.profile.model;
 const out=mind.forward(model,fixture.x)[1];
 check(out.every((p,k)=>close(p,fixture.out[k])),'Forward mismatch');
 const sample=[fixture.x,fixture.y];
 for(const [rows,rate,expected] of [
   [[],.2,model],[[sample],.2,fixture.after],[[sample,sample],.2,fixture.batch],
   [[sample],1000,fixture.stress] // Deliberately trigger gradient and weight limits.
 ]){
   const next=mind.train(model,rows,rate);
   check(Number.isFinite(next.loss),'Invalid training loss');
   for(const layer of ['w','v'])next.net[layer].forEach((row,i)=>row.forEach((value,j)=>
     check(close(value,expected[layer][i][j]),'Gradient mismatch '+layer+' '+i+','+j+' rate '+rate)));
 }
 check(mind.choose('load_counts',{},false)===true,'Expected lower latency MCP route');
 check(mind.choose('save_invoice',{},false)===null,'Write routing');
 const routePlan=mind.status().lastPlan;
 check(routePlan.counterfactual.kind==='historical-model-estimate' &&
  routePlan.counterfactual.selectedRoute==='mcp' && routePlan.counterfactual.alternativeRoute==='api' &&
  routePlan.counterfactual.samples.selected>=4 && routePlan.counterfactual.samples.alternative>=4,
  'Counterfactual route estimate missing or ungrounded');
 const dependencyPlan=mind.plan(['gst','stock','counts'],['taxRules']);
 check(dependencyPlan.steps[0].join()==='gst' && dependencyPlan.invalidationCauses.gst.join()==='taxRules' &&
  dependencyPlan.invalidationCauses.stock.length===0 &&
  dependencyPlan.dependencyOrder.indexOf('invoices')<dependencyPlan.dependencyOrder.indexOf('gst'),
  'Dependency pruning or ordering failed');
 check(mind.plan(['gst','stock'],['unknown-source']).steps[0].length===2,'Unknown change did not request full recomputation');
 let cycleDetected=false;
 try {
  mind.load({...fixture.profile,dependencies:{pnl:['ledger'],ledger:['pnl']}});
  mind.plan(['pnl']);
 } catch(error) { cycleDetected=/Circular report dependency/.test(error.message); }
 check(cycleDetected,'Circular dependency was not rejected');
 mind.load(fixture.profile);
 const ctx={authenticated:true,database:'demo',account:'test',fy:'FY 2026-27',role:'admin'};
 const m=BillCraftMCP,ai=BillCraftMicroAI;
 m.setContextProvider(()=>ctx);
 const calls=[];
 m.setTransport(async(action,{tool,args})=>{
   if(action==='ai_settings_get')return {ok:true,financialYear:ctx.fy,
     preferences:{options:{learning:ctx.account==='test',adaptive:true}}};
   calls.push(tool);
   if(tool==='learn.record')check(args.receipts.length===1,'Receipt missing');
   return {result:{financialYear:ctx.fy,digitalMind:fixture.profile}};
 });
 await ai.boot(ctx.database,ctx.fy,ctx.role);
 check(m.outbound('load_counts').headers['X-BillCraft-Mind']==='1','Opt in');
 await m.inbound('load_counts',{}, {ok:true,counts:{}},JSON.stringify({mind:'<?=$first?>'}),10);
 await ai.flushLearningBuffer();
 check(calls.join()==='learn.profile,learn.record','Unexpected calls '+calls);
 check(m.mindStatus().revision===model.revision,'Model reload');
 ctx.account='second';
 check(m.mindStatus().revision===0,'Scope leak');
 await ai.syncPreferences();
 check(m.mindStatus()===null,'Learning switch');
 document.body.textContent='PASS neural parity, gradients, selection, graph, sync, scope, preferences and incremental GST';
})().catch(error=>document.body.textContent='FAIL '+error.stack);
</script>
