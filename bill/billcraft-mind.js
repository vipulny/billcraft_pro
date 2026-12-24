'use strict';
window.BillCraftDigitalMind = function createMind() {
  const tasks=['load_counts','search_suggestions','load_record','load_page','calculate_invoice','db.report','calc.split_summary'];
  const fallbackGraph={
    pnl:['ledger','purchases','expenses'],gst:['invoices','purchases','taxRules'],
    stock:['invoices','purchases','products'],receivables:['invoices','payments'],
    payables:['purchases','payments'],tds:['payments','taxRules'],
    counts:['registers'],cards:['ledger','registers'],ledger:['invoices','payments'],
    registers:['invoices','purchases','payments','expenses','products']
  };
  let saved=null, pending=[], shadow=null, evaluation=null, lastPlan=null, knowledgeState=Object.create(null);
  function validWeights(net){
    if(!net || !Array.isArray(net.w) || !Array.isArray(net.v) || !net.w.length || !net.v.length) return false;
    const finite=rows=>rows.every(r=>Array.isArray(r) && r.every(v=>Number.isFinite(v) && Math.abs(v)<=8));
    return finite(net.w) && finite(net.v);
  }
  function fyBounds(fy){
    const m=/^(?:FY\s+)?(\d{4})-(\d{2})$/i.exec(String(fy||'').trim());
    if(!m || ((Number(m[1])+1)%100)!==Number(m[2])) return null;
    const y=Number(m[1]);
    return {start:y+'-04-01',end:(y+1)+'-03-31'};
  }
  function features(task,route,units) {
    return [...tasks.map(t=>Number(t===task)),Number(route),Math.log1p(units)/Math.log(1001),Number(units>=10)];
  }
  function forward(net,x){
    const layer=(rows,inputs,fn)=>rows.map(weights=>{
      let sum=weights[inputs.length];
      for(let i=0;i<inputs.length;i++)sum+=inputs[i]*weights[i];
      return fn(sum);
    });
    const h=layer(net.w,x,Math.tanh);
    return [h,layer(net.v,h,z=>1/(1+Math.exp(-z)))];
  }
  // A browser challenger never becomes the serving model. PHP rechecks the receipts.
  function train(net,rows,rate){
    const next=JSON.parse(JSON.stringify(net));
    if (!rows.length) return {net:next,loss:0};
    // Match DigitalMind::train: clip each delta before applying it.
    const clip = value => Math.max(-2,Math.min(2,value));
    let loss=0;
    for(const [x,y] of rows){
      const [h,out]=forward(net,x), back=h.map(()=>0);
      out.forEach((p,k)=>{
        const d=clip((p-y[k])*p*(1-p)*rate/rows.length);
        loss+=(p-y[k])**2;
        h.forEach((v,j)=>{back[j]+=d*net.v[k][j];next.v[k][j]-=d*v;});
        next.v[k][h.length]-=d;
      });
      back.forEach((g,j)=>{
        const delta=clip(g*(1-h[j]*h[j]));
        [...x,1].forEach((v,i)=>{next.w[j][i]-=delta*v;});
      });
    }
    // Once per batch, regularize weights but leave the final bias untouched.
    const scale=1-0.0001*rate;
    for (const layer of [next.v,next.w]) {
      for (const weights of layer) {
        for (let i=0;i<weights.length-1;i++) {
          weights[i]=Math.max(-7.9,Math.min(7.9,weights[i]*scale));
        }
      }
    }
    return {net:next,loss:loss/(4*rows.length)};
  }
  function load(profile){
    if(profile?.version!==1) return;
    if(saved?.model?.digest!==profile.model?.digest){shadow=null;evaluation=null;}
    saved=profile;
    const now=Date.now()/1000;
    knowledgeState={
      model:{status:validWeights(profile.model)?'verified':'outdated',source:'signed_server_digest',version:profile.sourceRevision||null,reliability:validWeights(profile.model)?0.95:0.2},
      dependencies:{status:'verified',source:'authoritative_source_graph',version:profile.sourceRevision||null,reliability:1.0,immutable:true},
      cases:{status:Object.values(profile.cases||{}).some(c=>now-c.at>30*86400)?'outdated':'verified',source:'signed_server_receipt',version:profile.sourceRevision||null}
    };
  }
  function collect(token){
    if(typeof token!=='string'||token.length>640||!token.includes('.')) return;
    pending.push(token);
    if(pending.length>40) pending.shift();
  }
  function drain(){
    const tokens=pending.splice(0,30);
    if(saved?.model){
      const rows=[];
      for(const token of tokens){
        try{
          const [v,,id,task,route,units,ms,bytes,,ok]=JSON.parse(atob(token.split('.')[0]));
          if(v!==1 || !tasks.includes(task) || parseInt(id.slice(0,4),16)%5===0) continue;
          rows.push([features(task,route,units),[Math.log1p(ms)/Math.log(120001),Math.log1p(bytes)/Math.log(16777217),Number(ms>=450),ok]]);
        }catch{}
      }
      if(rows.length){
        const challenger=train(shadow||saved.model,rows,Math.min(.65,Math.max(.04,saved.rate)));
        shadow=challenger.net;
        evaluation={trainingLoss:challenger.loss,n:rows.length};
      }
    }
    return tokens;
  }
  function predict(task,route,units){
    if(!saved?.model || !tasks.includes(task)) return null;
    const x=features(task,route,units);
    const [,y]=forward(saved.model,x);
    if(!y.every(Number.isFinite)) return null;
    let slow=y[2];
    if(saved.distillation?.activated && Array.isArray(saved.distillation.weights) && saved.distillation.weights.length===x.length+1){
      const w=saved.distillation.weights;
      const z=x.reduce((acc,v,i)=>acc+v*w[i],w[x.length]);
      const studentSlow=1/(1+Math.exp(-z));
      if(Number.isFinite(studentSlow)) slow=studentSlow;
    }
    return {ms:Math.expm1(y[0]*Math.log(120001)),bytes:Math.expm1(y[1]*Math.log(16777217)),slow,success:y[3]};
  }
  function choose(task,payload,pressure){
    if(!saved?.model || !tasks.slice(0,3).includes(task)) return null;
    const units=task==='search_suggestions'?Math.min(15,Math.max(1,Number(payload.limit||8))):1;
    const options=[];
    const total=saved.metrics.samples;
    const threshold=Math.min(.95,.80+saved.metrics.errors/Math.max(1,total));
    for(const route of [0,1]){
      const c=saved.cases[task+':'+route+':'+(units>=10?'large':'small')];
      const edge=task+'>'+(route?'mcp':'api');
      const model=predict(task,route,units);
      if(!model||!c||c.n<4||Date.now()/1000-c.at>30*86400||!(saved.graph[edge]>=3)) return null;
      const expectedMs=.8*c.ms+.2*model.ms;
      // Contextual upper confidence bound on reward, restricted to approved routes.
      const explore=Math.min(.08,.03*Math.sqrt(Math.log(1+total)/c.n));
      const risk=(1-c.confidence)*.8+(1-model.success)*.2;
      const cost=Math.log1p(expectedMs)+risk*5+model.slow+
        Math.log1p(c.queries)*(pressure ? .35 : .08)+Math.log1p(.8*c.bytes+.2*model.bytes)*.05-explore;
      options.push({route,expectedMs,risk,cost,success:c.wins/c.n,queries:c.queries,bytes:model.bytes,samples:c.n});
    }
    if(!options.every(o=>Number.isFinite(o.cost))) return null;
    const [api,mcp]=options;
    const selected=mcp.success>=threshold && mcp.success>=api.success && mcp.cost<api.cost ? 1 : 0;
    const chosen=options[selected],alternative=options[1-selected];
    lastPlan={task,options,selected,threshold,counterfactual:{
      kind:'historical-model-estimate',
      selectedRoute:chosen.route?'mcp':'api',
      alternativeRoute:alternative.route?'mcp':'api',
      estimatedLatencyDeltaMs:alternative.expectedMs-chosen.expectedMs,
      estimatedResponseBytesDelta:alternative.bytes-chosen.bytes,
      observedQueryDelta:alternative.queries-chosen.queries,
      observedSuccessDelta:alternative.success-chosen.success,
      samples:{selected:chosen.samples,alternative:alternative.samples}
    },explanation:{
      purpose:'Select route for '+task,
      supportingEvidence:[
        'selected='+(chosen.route?'mcp':'api'),
        'expectedMs='+chosen.expectedMs.toFixed(2),
        'alternativeMs='+alternative.expectedMs.toFixed(2),
        'selectedSuccess='+chosen.success.toFixed(4),
        'samples='+chosen.samples+'/'+alternative.samples
      ],
      selectedStrategy:chosen.route?'mcp':'api',
      rejectedAlternatives:[{strategy:alternative.route?'mcp':'api',reason:selected?'higher cost or latency':'below success threshold or higher cost'}],
      confidence:Math.min(1,Math.min(chosen.samples,alternative.samples)/20),
      policyVersion:saved?.sourceRevision||'mind-v1',
      actualOutcome:'pending'
    }};
    return Boolean(selected);
  }
  function recordOutcome(outcome){
    if(lastPlan?.explanation) lastPlan.explanation.actualOutcome=String(outcome||'observed');
  }
  function diagnose(){
    const issues=[];
    if(saved && !validWeights(saved.model)) issues.push({domain:'corrupted_memory',severity:'high',probableCause:'Loaded DigitalMind weights failed finite/bounds check.',recoveryOptions:['rollback_to_previous_model','reset_local_mind']});
    if(saved?.rollback) issues.push({domain:'model_loading',severity:'medium',probableCause:'Server fell back to previous verified model checkpoint.',recoveryOptions:['retrain_on_fresh_receipts']});
    if(evaluation && saved?.metrics?.baseline?.loss && evaluation.trainingLoss>saved.metrics.baseline.loss*1.5) issues.push({domain:'prediction_errors',severity:'medium',probableCause:'Local shadow challenger loss exceeded baseline.',recoveryOptions:['discard_shadow_challenger']});
    try{dependencyOrder(saved?.dependencies||fallbackGraph);}catch(e){issues.push({domain:'inefficient_plans',severity:'high',probableCause:e.message,recoveryOptions:['restore_fallback_dependency_graph']});}
    return {status:issues.length?(issues.some(i=>i.severity==='high')?'critical':'degraded'):'healthy',issues,knowledge:knowledgeState};
  }
  function dependencyOrder(dependencies){
    if(!dependencies || typeof dependencies!=='object' || Array.isArray(dependencies)) throw Error('Invalid report dependency graph');
    const nodes=new Set(Object.keys(dependencies));
    for(const [name,deps] of Object.entries(dependencies)){
      if(!Array.isArray(deps) || deps.some(dep=>typeof dep!=='string' || !dep)) throw Error('Invalid dependencies for '+name);
      deps.forEach(dep=>nodes.add(dep));
    }
    const visiting=new Set(),visited=new Set(),ordered=[];
    function visit(name){
      if(visiting.has(name)) throw Error('Circular report dependency: '+[...visiting,name].join(' -> '));
      if(visited.has(name)) return;
      visiting.add(name);
      for(const dep of dependencies[name]||[]) visit(dep);
      visiting.delete(name);
      visited.add(name);
      ordered.push(name);
    }
    for(const name of nodes) visit(name);
    return ordered;
  }
  function plan(targets,changed){
    const dependencies=saved?.dependencies||fallbackGraph;
    const order=dependencyOrder(dependencies);
    const known=new Set(order);
    if(changed!=null && !Array.isArray(changed)) throw Error('Changed dependencies must be a list');
    if(changed?.some(key=>!known.has(key))) changed=null;
    const walk=(id,set)=>{
      if(set.has(id)) return;
      for(const dep of dependencies[id]||[]) walk(dep,set);
      set.add(id);
    };
    const needed=new Set(), slices=[],invalidationCauses={};
    for(const name of new Set(targets)){
      if(!['pnl','gst','stock','receivables','payables','tds','counts','cards'].includes(name)) throw Error('Unknown report');
      const path=new Set();
      walk(name,path);
      const causes=changed?[...new Set(changed.filter(key=>path.has(key)))]:[];
      invalidationCauses[name]=causes;
      if(changed && !causes.length) continue;
      path.forEach(key=>needed.add(key));
      slices.push(name);
    }
    // Order independent reads only when every slice has measured history.
    const costs=saved?.sliceCost;
    if(slices.every(k=>costs?.[k]?.n>=5 && Number.isFinite(costs[k].ms))){
      slices.sort((a,b)=>costs[a].ms-costs[b].ms);
    }
    const c=saved?.cases?.['calc.split_summary:1:small'];
    return {dependencies:[...needed],dependencyOrder:order.filter(name=>needed.has(name)),invalidationCauses,
      steps:slices.length?[slices]:[],prediction:slices.length&&c?.n>=4?predict('calc.split_summary',1,slices.length):null,
      expectedRequests:Number(slices.length>0),historicalSuccess:c?.n?c.wins/c.n:null,authority:'backend'};
  }
  return Object.freeze({load,collect,drain,choose,plan,predict,forward,train,diagnose,recordOutcome,fyBounds,
    pending:()=>pending.length,
    reset(){saved=shadow=evaluation=lastPlan=null;pending=[];knowledgeState=Object.create(null);},
    status:()=>JSON.parse(JSON.stringify({revision:saved?.model?.revision||0,width:saved?.model?.width||0,commandCount:saved?.commandCount||0,
      metrics:saved?.metrics||{},rate:saved?.rate,graph:saved?.graph||{},evaluation,lastPlan,knowledge:knowledgeState,rollback:saved?.rollback||false}))});
};
