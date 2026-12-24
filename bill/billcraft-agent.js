'use strict';
// Durable work is restricted to a closed vocabulary of repeatable report reads.
// The journal never contains arguments from chat, returned rows or monetary amounts.
window.BillCraftReportAgent = function createReportAgent({scope, live, read, health, learning, adaptive, sharedCost}) {
  // Transient calculations only. Persistent learning belongs to the admin database.
  const sessionLearning = window.billCraftModelCache ??= new Map();
  const allowed = new Set(['cards','counts','pnl','gst','stock','receivables','payables','tds']);
  const ranks = ['critical','high','medium','low'];
  const ttl = 300000, jobs = new Map();
  let active = false, timer, paused = false, owner = '', generation = 0;
  let memory = {}, history = [], durable = false, failures = 0, until = 0, lastErrorCategory = null;
  function classifyAgentError(e) {
    const s = Number(e?.status || 0);
    if ([401, 403, 428].includes(s)) return 'permission';
    if ([408, 429, 502, 503, 504].includes(s) || e?.name === 'TimeoutError' || e?.isTimeout === true || e?.isNetworkError === true) return 'transient';
    if (s === 409 || /unverified|mismatch|corrupt/i.test(String(e?.message || ''))) return 'data';
    if (/queue full|memory|budget|quota/i.test(String(e?.message || ''))) return 'resource';
    return 'permanent';
  }
  const key = () => 'bc.agent.reports.v1.' + owner;
  function plan(steps) {
    if (!Array.isArray(steps) || !steps.length || steps.length > 8) throw Error('Invalid report plan');
    return steps.map(step => {
      if (!Array.isArray(step) || !step.length || step.length > 8 || step.some(x=>!allowed.has(x))) throw Error('Invalid report slice');
      return [...new Set(step)].sort();
    });
  }
  function persist() {
    try {
      const pending = Array.from(jobs.values(), ({steps,priority,created,retries,next})=>({steps,priority,created,retries,next}));
      sessionStorage.setItem(key(),JSON.stringify({pending,paused,until}));
      durable = true;
    } catch { durable = false; }
    try {
      if (learning()) {
        const snapshot=JSON.stringify({memory,history});
        if(sessionLearning.get(key())!==snapshot){
          sessionLearning.set(key(),snapshot);
          window.BillCraftMicroAI?.queueModel?.(key());
        }
      }
    } catch {}
  }
  function audit(job,outcome,ms=0) {
    if (!learning()) return;
    const at=Date.now();
    history.push({at,outcome,ms:Math.round(ms),attempt:job.retries,expected:job.expected||0});
    history=history.filter(x=>x.at>at-7*86400000).slice(-32);
  }
  function settle(job,error,value) {
    jobs.delete(job.id);
    audit(job,error?'failed':'complete');
    persist();
    if(error) job.reject(error); else job.resolve(value);
  }
  function schedule(delay=0) {
    clearTimeout(timer);
    if (!paused && !active && jobs.size) timer=setTimeout(pump,Math.max(0,delay));
  }
  function check(job) {
    if (owner!==scope() || !live() || job.generation!==generation || !jobs.has(job.id) || job.cancelled) throw Error('Report cancelled or workspace changed');
    if (Date.now()-job.created>=ttl) throw Error('Report deadline exceeded');
  }
  async function pump() {
    if (active || paused || !jobs.size) return;
    if (owner!==scope() || !live()) return stop();
    const now=Date.now();
    const blocked=Math.max(until,health().until||0);
    const useCost=adaptive() && learning();
    let job, bestRank=Infinity, bestCost=Infinity, wake=Infinity;
    // Rank each waiting job once. A critical job ignores the ordinary cooldown.
    for (const item of jobs.values()) {
      const deadline=item.created+ttl;
      if (deadline<=now) { settle(item,Error('Report deadline exceeded')); continue; }
      const eligible=item.priority==='critical' ? item.next : Math.max(item.next,blocked);
      if (eligible>now) { wake=Math.min(wake,deadline,eligible); continue; }
      const age=now-item.created;
      const rank=Math.max(0,ranks.indexOf(item.priority)-Math.floor(age/15000));
      if (rank>bestRank) continue;
      let cost=0;
      if(useCost && age<15000){
        const key=item.steps[item.index].join(',');
        const sample=memory[key];
        const ms=sample?.confidence>=0.6 ? sample.ms : sharedCost?.(key);
        cost=Number.isFinite(ms) && ms>0 ? Math.min(2000,ms) : 500;
      }
      if(rank<bestRank || cost<bestCost || (cost===bestCost && item.created<job.created)){
        job=item; bestRank=rank; bestCost=cost;
      }
    }
    if(!job) { if(jobs.size) schedule(wake-now); return; }
    active=true;
    const step=job.steps[job.index], id=step.join(','), start=Date.now();
    const known=learning()?memory[id]:null;
    job.expected=known?.ms||0;
    try {
      check(job);
      const data=await read(step,job.priority,()=>check(job));
      check(job);
      if(!data || !data.slices || step.some(k=>!Object.hasOwn(data.slices,k)||!data.slices[k]||typeof data.slices[k]!=='object')) throw Error('Unverified report response');
      const ms=Math.max(1,Date.now()-start);
      if (learning()) {
        memory[id]={at:Date.now(),ms:Math.round(known?known.ms*0.75+ms*0.25:ms),confidence:Math.min(1,(known?.confidence||0)+0.2)};
        if(!known && Object.keys(memory).length>32) memory=Object.fromEntries(Object.entries(memory).sort((a,b)=>b[1].at-a[1].at).slice(0,32));
      }
      failures=until=0;
      audit(job,'verified',ms);
      job.results.push(data);
      job.index++;
      if(job.index===job.steps.length) settle(job,null,job.results);
      else persist();
    } catch(e) {
      if(job.generation!==generation || job.cancelled) return;
      if(owner!==scope() || !live()) return stop();
      const errCat=classifyAgentError(e);
      lastErrorCategory=errCat;
      const transient=errCat==='transient';
      if(known && learning()) known.confidence=Math.max(0,known.confidence-0.35);
      if(transient) {
        failures++;
        const delay=Math.max(Math.min(60000,1000*2**Math.min(failures-1,6)),Math.min(ttl,(Number(e.retryAfter)||0)*1000));
        job.next=Date.now()+delay;
        if(failures>=3 || e.status===429) until=job.next;
      }
      if(transient && job.retries<2 && job.next<job.created+ttl) {
        job.retries++;
        audit(job,'retry',Date.now()-start);
        persist();
      } else settle(job,e);
    } finally {
      if(job.generation===generation) { active=false; schedule(); }
    }
  }
  function add(steps,priority,saved) {
    steps=plan(steps);
    const id=JSON.stringify(steps);
    if(!ranks.includes(priority)) throw Error('Invalid priority');
    if(jobs.has(id)) {
      const job=jobs.get(id);
      if(ranks.indexOf(priority)<ranks.indexOf(job.priority)){job.priority=priority;persist();schedule();}
      return job.promise;
    }
    if(jobs.size>=24) throw Error('Report queue full');
    const job={id,steps,priority,generation,created:saved?.created??Date.now(),next:saved?.next??0,retries:saved?.retries??0,index:0,results:[]};
    job.promise=new Promise((resolve,reject)=>Object.assign(job,{resolve,reject}));
    jobs.set(id,job);
    audit(job,saved?'restored':'queued');
    persist();
    schedule();
    return job.promise;
  }
  function stop() {
    generation++;
    clearTimeout(timer);
    for(const j of jobs.values()) j.reject(Error('Report session ended or workspace changed'));
    jobs.clear();
    active=paused=durable=false;
    owner=''; history=[]; memory={}; failures=until=0;
  }
  function reload(){
    if(!live() || owner!==scope() || jobs.size)return;
    const now=Date.now();
    memory={};
    history=[];
    try {
      const record=learning() && JSON.parse(sessionLearning.get(key())||'{}');
      if(record) {
        memory=Object.fromEntries(Object.entries(record.memory||{}).filter(([id,m])=>id.split(',').every(x=>allowed.has(x)) &&
          m.at<=now && m.at>now-30*86400000 && Number.isFinite(m.ms)&&m.ms>0&&m.ms<=ttl&&Number.isFinite(m.confidence)&&m.confidence>=0&&m.confidence<=1).slice(0,32));
        history=(record.history||[]).filter(x=>x.at<=now&&x.at>now-7*86400000).slice(-32);
      }
    } catch {}
  }
  function start() {
    if(!live() || owner===scope()) return;
    stop();
    owner=scope();
    reload();
    const now=Date.now();
    try {
      const saved=JSON.parse(sessionStorage.getItem(key())||'{}');
      paused=saved.paused===true;
      until=Number.isFinite(saved.until)?Math.min(now+ttl,saved.until):0;
      for(const j of (saved.pending||[]).slice(0,24)){
        if(!Number.isInteger(j.created)||j.created>now||j.created<=now-ttl||!Number.isInteger(j.retries)||j.retries<0||j.retries>2||!Number.isFinite(j.next)) continue;
        try {add(j.steps,j.priority,j).catch(()=>{});} catch {}
      }
    } catch {}
  }
  return Object.freeze({
    start,stop,reload,
    forgetTimings(){memory={};history=[];},
    submit(steps,priority='medium'){
      if(!live()) throw Error('Sign in first');
      start();
      return add(steps,priority);
    },
    pause(value=true){start(); paused=!!value; if(owner) persist(); schedule();},
    cancel(steps){
      const job=jobs.get(JSON.stringify(plan(steps)));
      if(!job) return false;
      job.cancelled=true;
      settle(job,Error('Report cancelled'));
      schedule();
      return true;
    },
    status:()=>({paused,durable,active,pending:jobs.size,until:Math.max(until,health().until||0),failures,
      lastErrorCategory,learned:learning()?Object.keys(memory).length:0,health:health()})
  });
};
