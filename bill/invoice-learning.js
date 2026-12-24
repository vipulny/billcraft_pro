'use strict';
// Four two-input regressions. Only normalized aggregate statistics are persisted.
(function(global){
  // Transient calculations only. Persistent learning belongs to the admin database.
  const sessionLearning = global.billCraftModelCache ??= new Map();
  const cents=n=>Math.round(n*100);
  // Use the server’s half-cent threshold without adding a magnitude-dependent epsilon.
  const money=n=>{const whole=Math.floor(n*100);return (whole+Number(n>=(whole+.5)/100))/100;};
  const blank=()=>({rows:Array.from({length:4},()=>[0,0,0,0,0]),n:0,streak:0,checks:0,errors:0});
  function valid(s){
    return s?.rows?.length===4&&Array.isArray(s.rows)&&s.rows.every(r=>Array.isArray(r)&&r.length===5&&r.every(Number.isFinite))
      &&['n','streak','checks','errors'].every(k=>Number.isSafeInteger(s[k])&&s[k]>=0);
  }
  function weights(state){
    const model=[];
    for(const [aa,ab,bb,ay,by] of state.rows){
      const d=aa*bb-ab*ab;
      if(!(d>1e-6))return null;
      const pair=[(ay*bb-by*ab)/d,(by*aa-ay*ab)/d];
      if(pair.some(x=>!Number.isFinite(x)||Math.abs(x)>3||Math.abs(x-Math.round(x))>.002))return null;
      model.push(pair.map(Math.round));
    }
    return model;
  }
  function eligible(x){
    if(!x||x.pid||x.productId||x.product_id||x.batchId||x.batchNote)return false;
    const {qty,rate,ret=0,disc=0,gst=0}=x;
    return [qty,rate,ret,disc,gst].every(Number.isFinite)&&qty>0&&rate>=0&&qty*rate<1e8&&
      ret>=0&&ret<=qty&&disc>=0&&disc<=100&&gst>=0&&gst<=100;
  }
  function predict(w,x){
    if(!w||!eligible(x))return null;
    const {qty,rate,ret=0,disc=0,gst=0}=x;
    const f=(k,a,b)=>w[k][0]*a+w[k][1]*b;
    const net=f(0,qty,ret), gross=net*rate;
    const taxable=money(gross*f(1,1,disc/100));
    const tax=money(f(2,taxable,taxable*gst/100));
    const total=money(f(3,taxable,tax));
    return [net,taxable,tax,total].every(v=>v>=0&&Number.isFinite(v))?{net,taxable,tax,total}:null;
  }
  function observe(s,x,y,train=true){
    if(!eligible(x)||!y||!['net','taxable','tax','total'].every(k=>Number.isFinite(y[k])&&y[k]>=0))return;
    const guess=predict(weights(s),x);
    const match=guess&&Math.abs(guess.net-y.net)<1e-8&&['taxable','tax','total'].every(k=>cents(guess[k])===cents(y[k]));
    if(guess){
      s.checks++;
      if(match)s.streak++;
      else{s.errors++;s.streak=0;}
    }else s.streak=0;
    if(!train)return Boolean(match);
    const gross=y.net*x.rate;
    const examples=[[x.qty,x.ret||0,y.net],[gross,gross*(x.disc||0)/100,y.taxable],
      [y.taxable,y.taxable*(x.gst||0)/100,y.tax],[y.taxable,y.tax,y.total]];
    examples.forEach(([a,b,t],i)=>{
      const scale=Math.max(1,a,b,t);
      a/=scale;b/=scale;t/=scale;
      const products=[a*a,a*b,b*b,a*t,b*t];
      s.rows[i]=s.rows[i].map((v,k)=>v*(s.n>=512?.998:1)+products[k]);
    });
    s.n++;
    return Boolean(match);
  }
  function create(){
    let current,model,w;
    const key=scope=>'bc.invoice.regression.v2.'+scope;
    function select(scope){
      if(current===scope&&model)return;
      current=scope;
      let saved;
      try{saved=JSON.parse(sessionLearning.get(key(scope)));}catch{}
      const seed=global.BillCraftInvoiceSeed;
      model=valid(saved)?saved:valid(seed)?JSON.parse(JSON.stringify(seed)):blank();
      w=weights(model);
    }
    function learn(scope,input,result){
      if(!result?.invoiceMathVerified||result.ok!==true||input?.invType!=='Tax Invoice'||!Array.isArray(input.items))return;
      const lines=result.totals?.lines;
      if(!Array.isArray(lines)||lines.length!==input.items.length)return;
      select(scope);
      for(let i=0;i<Math.min(lines.length,64);i++){
        const x=input.items[i],y=lines[i];
        if(!eligible(x)||!eligible(y)||!['qty','rate','ret','disc','gst'].every(k=>(x[k]??0)===y[k]))continue;
        observe(model,x,y);
      }
      w=weights(model);
      try{sessionLearning.set(key(scope),JSON.stringify(model));global.BillCraftMicroAI?.queueModel?.(key(scope));}catch{}
    }
    function ready(){return !!w&&model.streak>=24&&model.n>=48;}
    function estimate(scope,item){
      select(scope);
      return ready()?predict(w,item)?.total??null:null;
    }
    function report(scope){
      select(scope);
      const checks=model.checks||0;
      const hits=Math.max(0,checks-(model.errors||0));
      return {ready:ready(),samples:model.n,streak:model.streak||0,checks,errors:model.errors,
        accuracyPct:checks>0?Math.round(hits*1000/checks)/10:null,seed:global.BillCraftInvoiceSeed?.n||0};
    }
    function invalidate(scope){
      if(current===scope){current=null;model=w=null;}
      try{sessionLearning.delete(key(scope));}catch{}
    }
    return {learn,estimate,report,invalidate};
  }
  global.BillCraftInvoiceLearning={create,blank,weights,observe,predict};
})(typeof window==='undefined'?globalThis:window);
