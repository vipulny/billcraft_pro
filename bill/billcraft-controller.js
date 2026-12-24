'use strict';
window.BillCraftController=function controller({context,send,notice,changed}){
  const object=x=>!!x&&typeof x==='object'&&!Array.isArray(x);
  const count=x=>Number.isSafeInteger(x)&&x>=0;
  const rows=x=>Array.isArray(x)&&x.every(object);
  const keys=x=>object(x)&&Object.keys(x).length>0;
  const counts=x=>keys(x)&&Object.values(x).every(count);
  const bad=action=>{throw Object.assign(Error('Incomplete or inconsistent PHP response for '+action+'. Check server status before retrying.'),{unverified:true,action});};
  let revision='',changes=0,invalid=0;
  function verify(action,p,r,meta){
    if(meta?.sourceRevision && /^[a-f0-9]{24}$/.test(meta.sourceRevision)){
      let old=revision;
      const current=scope();
      if(current)try{
        const key='bc.controller.source.'+current;
        const previous=localStorage.getItem(key);
        if(previous && previous!==meta.sourceRevision)old=previous;
        if(previous!==meta.sourceRevision)localStorage.setItem(key,meta.sourceRevision);
      }catch{}
      revision=meta.sourceRevision;
      if(old && old!==revision){changes++;try{changed(revision);}catch{}}
    }
    if(!object(r)||r.ok!==true) return bad(action);
    if(p.financialYear && r.financialYear && String(p.financialYear).replace(/^FY /,'')!==String(r.financialYear).replace(/^FY /,'') &&
       ['load_counts','load_record','load_page','calculate_invoice','save_invoice','check_invoice_save_status','search_suggestions'].includes(action)) return bad(action);
    switch(action){
      case 'load_counts': if(!counts(r.counts))bad(action); break;
      case 'load_record':
        if(!object(r.record)||r.collection!==p.collection||String(r.recordId)!==String(p.recordId).trim()||
          (r.record.id!=null && String(r.record.id)!==String(p.recordId).trim()))bad(action);
        break;
      case 'load_page':
        if(p.fifoIds){if(!rows(r.rates))bad(action);break;}
        if(!rows(r.records)||r.collection!==p.collection||!count(r.total)||!count(r.limit)||!r.limit||
            r.records.length>r.limit||r.records.length>r.total||!count(r.page)||!count(r.totalPages))bad(action);
        break;
      case 'search_suggestions': if(!rows(r.records)||p.collection!==r.collection)bad(action);break;
      case 'calculate_invoice': {
        if(p.invoice?.checkStockOnly===true){
          if(r.stockChecked!==true)bad(action);
          break;
        }
        const t=r.totals;
        if(!object(t)||!rows(t.lines)||!['taxable','cgst','sgst','igst','gst','rawTotal','total','roundOff']
          .every(k=>Number.isFinite(t[k])&&Number.isSafeInteger(Math.round(t[k]*100))))bad(action);
        const cents=k=>Math.round(t[k]*100);
        const tax=cents('cgst')+cents('sgst')+cents('igst');
        if(tax!==cents('gst')||cents('taxable')+(t.rcm==='Yes'?0:tax)!==cents('rawTotal')||
          cents('rawTotal')+cents('roundOff')!==cents('total')||
          (String(p.invoice?.rcm||'').trim().toLowerCase()==='yes')!==(t.rcm==='Yes'))bad(action);
        break;
      }
      case 'save_invoice':
        if(!r.invoice?.id||!r.invoice.no||String(p.invoice?.id)!==String(r.invoice.id))bad(action);
        break;
      case 'check_invoice_save_status':
        if(typeof r.saved!=='boolean'||(r.saved&&!r.invoice?.id))bad(action);
        break;
      case 'mcp_call':{
        const a=p.args||{},d=r.result;
        if(r.tool!==p.tool||!object(d))bad(action);
        if(p.tool==='calc.split_summary' && (d.financialYear!==p.financialYear||!object(d.slices)||
          (a.slices||[]).some(k=>!Object.hasOwn(d.slices,k))||('counts' in d.slices&&!counts(d.slices.counts))))bad(action);
        if(p.tool==='db.report'&&(!Array.isArray(d.rows)||typeof d.answer!=='string'))bad(action);
        if(p.tool==='db.paginate'&&(!rows(d.records)||!object(d.pagination)||d.collection!==a.collection))bad(action);
        if(p.tool==='db.search'&&(!rows(d.records)||d.collection!==(a.collection||'products')))bad(action);
        if(p.tool==='db.record'&&(!object(d.record)||d.collection!==a.collection||String(d.recordId)!==String(a.recordId)))bad(action);
        break;
      }
      case 'mcp_batch':
        if(!Array.isArray(r.results)||!r.results.length||!Array.isArray(p.tasks)||
           (r.results.length!==p.tasks.length&&!(p.boundedReads&&r.more===true&&r.results.length<p.tasks.length)))bad(action);
        r.results.forEach((x,i)=>{
          const task=p.tasks[i];
          if(typeof x?.ok!=='boolean'||task.tool!==x.tool||(task.id!=null&&String(x.id)!==String(task.id)))bad(action);
          if(x.ok)verify('mcp_call',{...task,financialYear:p.financialYear},x);
        });
        break;
    }
    return r;
  }

  // The queue stores encrypted new invoices. Other uncertain writes have review
  // receipts only. No stored command can select an arbitrary PHP endpoint.
  const encoder=new TextEncoder();
  const digest=async text=>Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',encoder.encode(text))),n=>n.toString(16).padStart(2,'0')).join('');
  const scope=()=>{const c=context();return c?.authenticated && !c.loggingOut && c.database && c.account && c.fy && c.role!=='read'
      ?JSON.stringify([c.database,c.account,c.fy,c.role]):'';};
  let dbPromise,busy=false,emptyScope='',lastCheck=0;
  function database(){
    return dbPromise??=new Promise((resolve,reject)=>{
      const req=indexedDB.open('billcraft-recovery-v1',1);
      req.onupgradeneeded=()=>{
        req.result.createObjectStore('keys');
        req.result.createObjectStore('jobs',{keyPath:'id'}).createIndex('scope','scope');
      };
      req.onerror=()=>reject(req.error);
      req.onblocked=()=>reject(Error('Recovery storage blocked'));
      req.onsuccess=()=>resolve(req.result);
    });
  }
  async function store(name,op,write=false){
    const db=await database();
    return new Promise((resolve,reject)=>{
      const tx=db.transaction(name,write?'readwrite':'readonly');
      const req=op(tx.objectStore(name));
      tx.oncomplete=()=>resolve(req.result);
      tx.onabort=()=>reject(tx.error);
    });
  }
  const put=j=>store('jobs',s=>s.put(j),true);
  const get=id=>store('jobs',s=>s.get(id));
  const list=key=>store('jobs',s=>s.index('scope').getAll(key));
  async function keyFor(hash){
    const old=await store('keys',s=>s.get(hash));
    if(old) return old;
    const key=await crypto.subtle.generateKey({name:'AES-GCM',length:256},false,['encrypt','decrypt']);
    try{await store('keys',s=>s.add(key,hash),true);return key;}
    catch{return store('keys',s=>s.get(hash));}
  }
  const params=j=>({name:'AES-GCM',iv:j.iv,additionalData:encoder.encode(JSON.stringify([j.id,j.scope,j.at,j.action]))});
  const manual=new Set(['save_invoice','save_payment','save_stock_movement','save_purchase_entry',
    'save_journal_entry','save_contra_entry','save_expense','pay_expense','ledger_post','save_tax_payment','save_tds_payment']);
  const transient=e=>e?.isNetworkError||e?.isTimeout||[408,429,502,503,504].includes(e?.status);
  function classifyError(e,action=''){
    const s=Number(e?.status||0), msg=String(e?.message||e?.error||'');
    let category='permanent';
    if([401,403,428].includes(s)||/unauthorized|permission|read-only|owner|guardian/i.test(msg))category='permission';
    else if(s===409||e?.unverified||/mismatch|reconcil|corrupt|changed while offline|digest/i.test(msg))category='data';
    else if(transient(e)||/timeout|network|deadlock/i.test(msg))category='transient';
    else if(/storage|quota|budget|memory|queue full/i.test(msg))category='resource';
    const isFinancialWrite=manual.has(action);
    return {category,retryAllowed:category==='transient'&&!isFinancialWrite,requiresIdempotencyCheck:isFinancialWrite,
      strategy:isFinancialWrite?'verify_transaction_status_first':category==='transient'?'retry_with_backoff':category==='permission'?'require_auth_or_admin':category==='data'?'review_and_reconcile':category==='resource'?'safe_queue':'fail_fast'};
  }
  async function finish(job,state){
    const {id,scope,action,at}=job;
    await put({id,scope,action,at,state,closed:Date.now()});
  }
  async function run(action,payload,execute){
    const owner=scope(),c=context();
    if(!owner||c.fy!==payload.financialYear||payload._csrfRetried)return execute();
    const draft=action==='save_invoice'&&/^draft_[a-zA-Z0-9-]{1,70}$/.test(payload.draftId)&&
      typeof payload.invoice?.id==='string'&&payload.invoice.id;
    let job;
    if(draft){
      try{
        const hash=await digest(owner);
        const id=await digest(owner+'|'+payload.draftId);
        const existing=await get(id);
        if(existing&&!existing.closed)throw Object.assign(Error('This draft is pending confirmation. Check Recovery before another save.'),{pending:true});
        const iv=crypto.getRandomValues(new Uint8Array(12));
        const entry={id,scope:hash,action,iv,at:Date.now(),attempts:0,next:Date.now()+45000,state:'checking'};
        const data={invoice:payload.invoice,draftId:payload.draftId,revision:c.revision,currency:c.currency,source:revision};
        entry.data=await crypto.subtle.encrypt(params(entry),await keyFor(hash),encoder.encode(JSON.stringify(data)));
        if(existing)await put(entry);else await store('jobs',s=>s.add(entry),true);
        job=entry;emptyScope='';
      }catch(e){
        if(e.pending||e.name==='ConstraintError')throw e;
        notice('Recovery storage unavailable. Verify the invoice manually if disconnected.');
      }
    }
    if(owner!==scope()){
      if(job)await finish(job,'not sent');
      throw Error('Workspace changed.');
    }
    try{
      // Recovery in any tab must wait for this draft's queued submission.
      const result=job && navigator.locks
        ? await navigator.locks.request('bc-draft-'+job.id,execute)
        : await execute();
      if(job)await finish(job,'confirmed').catch(()=>notice('Invoice confirmed. Local recovery status needs checking.'));
      return result;
    }catch(e){
      try{
        if(job && transient(e)){
          job.next=Date.now()+Math.max(3000,(Number(e.retryAfter)||0)*1000);
          job.state=navigator.locks?'pending':'review';
          await put(job);
          if(navigator.locks)e.recoveryPending=true;
          else notice('Automatic retry unavailable. Check the invoice on the server.');
        }else if(job && !e.unverified && e.status>=400 && e.status<500)await finish(job,'rejected');
        else if(job||transient(e)||e.unverified||e.status>=500){
          const review=job||{scope:await digest(owner),id:crypto.randomUUID(),action,at:Date.now()};
          if(!job && manual.has(action)){
            const body=JSON.stringify(payload,(key,value)=>/password|credential|token|session|connection|secret|csrf/i.test(key)?undefined:value);
            if(body.length<=1048576){
              review.iv=crypto.getRandomValues(new Uint8Array(12));
              review.manual=await crypto.subtle.encrypt(params(review),await keyFor(review.scope),encoder.encode(body));
            }
          }
          await put({...review,state:'review'});
        }
      }catch{notice('Local recovery failed. Check the server before another save.');}
      throw e;
    }
  }
  async function reconcile(job,owner){
    const c=context();
    const live=()=>owner===scope()&&!context().loggingOut;
    if(!live()||job.closed||job.action!=='save_invoice'||!job.data||job.state==='review'||job.next>Date.now())return;
    try{
      const data=JSON.parse(new TextDecoder().decode(await crypto.subtle.decrypt(params(job),await keyFor(job.scope),job.data)));
      if(!live())return;
      const status=await send('check_invoice_save_status',{draftId:data.draftId,financialYear:c.fy,_bypassMcpCache:true});
      if(!live())return;
      if(status?.ok!==true || typeof status.saved!=='boolean')throw Error('Invalid status');
      if(status.saved){
        if(status.invoice?.id!==data.invoice.id)throw Error('Draft mismatch');
        await finish(job,'confirmed');
        notice('Pending invoice confirmed by PHP.');
        return;
      }
      if(!data.source||data.source!==revision||data.currency!==c.currency||!count(data.revision)||
        data.revision!==c.revision||Date.now()-job.at>900000||job.at>Date.now()||job.attempts>=3)throw Error('Review required');
      job.attempts++;job.next=Date.now()+45000;
      await put(job);
      if(!live())return;
      const confirmed=await send('save_invoice',{invoice:data.invoice,draftId:data.draftId,financialYear:c.fy,
        recovery:{revision:data.revision,source:data.source,currency:data.currency,database:c.database,account:c.account,role:c.role}});
      if(confirmed?.ok!==true||confirmed.invoice?.id!==data.invoice.id)throw Error('Invalid confirmation');
      await finish(job,'recovered');
      if(live())notice('Queued invoice saved and confirmed by PHP.');
    }catch(e){
      if(transient(e)){
        job.failures=(job.failures||0)+1;
        job.next=Date.now()+Math.max((Number(e.retryAfter)||0)*1000,Math.min(120000,5000*2**Math.min(job.failures,5)));
        job.state=job.failures<6?'pending':'review';
      }else job.state='review';
      await put(job);
      if(live()&&job.state==='review')notice('Unconfirmed invoice requires review in Micro AI Recovery.');
    }
  }
  async function resume(){
    const owner=scope();
    if(!owner||busy||!navigator.locks||!globalThis.indexedDB||!crypto.subtle||
      (emptyScope===owner&&Date.now()-lastCheck<30000))return;
    busy=true;
    try{
      const hash=await digest(owner);
      await navigator.locks.request('bc-recovery-'+hash,{ifAvailable:true},async lock=>{
        if(!lock||scope()!==owner)return;
        const jobs=await list(hash);
        const next=jobs.filter(x=>x.data&&!x.closed&&x.state!=='review'&&x.next<=Date.now()).sort((a,b)=>a.at-b.at)[0];
        if(next)await navigator.locks.request('bc-draft-'+next.id,{ifAvailable:true},async draftLock=>{
          if(draftLock)await reconcile(next,owner);
        });
        else if(!jobs.some(j=>j.data&&!j.closed&&j.state!=='review')){emptyScope=owner;lastCheck=Date.now();}
        for(const j of jobs.filter(x=>x.closed).sort((a,b)=>b.closed-a.closed).slice(40))
          await store('jobs',s=>s.delete(j.id),true);
      });
    }catch{emptyScope=owner;lastCheck=Date.now();}
    finally{busy=false;}
  }
  async function history(){
    const owner=scope();
    if(!owner)return [];
    const jobs=await list(await digest(owner));
    return owner===scope()?jobs.map(({action,id,state,at,closed,data,manual})=>({action,id,state,at,closed,inspect:!!(data||manual)})).sort((a,b)=>b.at-a.at):[];
  }
  async function inspect(id){
    const owner=scope(),job=await get(id);
    if(!owner||!job||job.closed||job.scope!==await digest(owner))throw Error('Unavailable');
    const bytes=await crypto.subtle.decrypt(params(job),await keyFor(job.scope),job.data||job.manual);
    if(owner!==scope())throw Error('Workspace changed');
    const body=JSON.parse(new TextDecoder().decode(bytes));
    return job.data?{draftId:body.draftId,invoice:body.invoice}:body;
  }
  async function stopRetry(id){
    const owner=scope(),hash=await digest(owner);
    if(!owner)throw Error('Sign in first');
    const stop=async()=>{
      const job=await get(id);
      if(owner!==scope()||job?.scope!==hash||job.closed)throw Error('Recovery status changed');
      await finish(job,'manual review');
    };
    if(navigator.locks)await navigator.locks.request('bc-recovery-'+hash,stop);
    else await stop();
  }
  return Object.freeze({run,resume,history,inspect,stopRetry,classifyError,
    verify(action,p,r,meta){try{return verify(action,p,r,meta);}catch(e){invalid++;throw e;}},
    metrics:()=>({revision,changes,invalid})});
};
