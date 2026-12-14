<?php
if(PHP_SAPI!=='cli')exit;
?><!doctype html><meta charset="utf-8"><body>RUNNING
<script><?=file_get_contents(__DIR__.'/../bill/billcraft-controller.js')?></script>
<script>
(async()=>{
 <?php foreach(['billcraft.js','billcraft-agent.js','billcraft-micro-ai.js','billcraft-business-learning.js','sw.js'] as $file)
     echo 'new Function('.json_encode(file_get_contents(__DIR__.'/../bill/'.$file),JSON_THROW_ON_ERROR).");\n"; ?>
 const assert=(ok,msg)=>{if(!ok)throw Error(msg)};
 const reject=async fn=>{try{await fn()}catch(e){return e}throw Error('Invalid result accepted')};
 const now=Date.now();let offset=0;
 Date.now=()=>now+offset;
 const c={database:'fixture',account:'owner',authenticated:true,role:'admin',revision:10,currency:'INR',fy:'FY 2026-27'};
 const calls=[];
 let wasSaved=false,changed=0;
 const create=()=>BillCraftController({context:()=>c,notice:()=>{},changed:()=>changed++,send:async(a,p)=>{
   calls.push(a);
   if(a==='check_invoice_save_status')return {ok:true,saved:wasSaved,invoice:{id:'row'}};
   assert(p.recovery.revision===10,'Incorrect revision');
   return {ok:true,invoice:{id:p.invoice.id}};
 }});
 const x=create(),header={sourceRevision:'abcd'.repeat(6)};
 x.verify('load_counts',{}, {ok:true,counts:{products:2}},header);
 await reject(()=>x.verify('load_record',{recordId:'A',collection:'products'},{ok:true,recordId:'B',record:{},collection:'products'}));
 const totals={lines:[],taxable:100,gst:18,cgst:9,sgst:9,igst:0,rcm:'No',total:118,rawTotal:118,roundOff:0};
 x.verify('calculate_invoice',{invoice:{}},{ok:true,totals});
 await reject(()=>x.verify('calculate_invoice',{invoice:{}},{ok:true,totals:{...totals,total:117}}));
 const task={id:'0',tool:'db.search',args:{collection:'products'}};
 const part={...task,ok:true,result:{records:[],collection:'products'}};
 x.verify('mcp_batch',{tasks:[task,task],boundedReads:true},{ok:true,results:[part],more:true});
 await reject(()=>x.verify('mcp_batch',{tasks:[task,task]},{ok:true,results:[part]}));
 const save=async(suffix)=>{
    const payload={financialYear:c.fy,draftId:'draft_'+suffix,invoice:{id:'row',customer:'PRIVATE',items:[{qty:1}]}};
    const e=await reject(()=>x.run('save_invoice',payload,async()=>{throw Object.assign(Error('offline'),{isNetworkError:true})}));
    assert(e.recoveryPending,'Unconfirmed write not journaled '+e.message);
    offset+=5000;
 };
 await save(crypto.randomUUID());
 const y=create();
 y.verify('sync_heartbeat',{}, {ok:true},header);
 c.account='other';await y.resume();assert(!calls.length,'Cross-account');
 c.account='owner';await y.resume();
 assert(calls.join()==='check_invoice_save_status,save_invoice','Recovery order '+calls);
 await y.resume();assert(calls.length===2,'Duplicate replay');
 wasSaved=true;
 await save(crypto.randomUUID());await x.resume();
 assert(calls.length===3 && calls[2]==='check_invoice_save_status','Replayed committed invoice');
 wasSaved=false;await save(crypto.randomUUID());c.revision++;await x.resume();
 assert(calls.length===4 && calls[3]==='check_invoice_save_status','Stale replay');
 const history=await x.history();
 assert(history.some(j=>j.state==='review')&&!JSON.stringify(history).includes('PRIVATE'),'Expected private review');
 await x.stopRetry(history.find(j=>j.state==='review').id);
 const pay={financialYear:c.fy,payment:{amount:18},token:'secret'};
 await reject(()=>x.run('save_payment',pay,async()=>{throw Object.assign(Error('timeout'),{isTimeout:true})}));
 const review=(await x.history()).find(j=>j.action==='save_payment');
 const snapshot=await x.inspect(review.id);
 assert(review.state==='review' && snapshot.payment.amount===18 && !snapshot.token,'Manual review payload');
 c.account='other';await reject(()=>x.inspect(review.id));c.account='owner';
 offset+=100000;await x.resume();assert(calls.length===4,'Payment replayed');
 x.verify('sync_heartbeat',{}, {ok:true},{sourceRevision:'ffff'.repeat(6)});
 assert(changed===1,'Missing revision invalidation');
 document.body.textContent='PASS Chrome IndexedDB recovery, duplicate suppression, isolation, stale revision, validation';
})().catch(e=>document.body.textContent='FAIL '+e.stack);
</script>
