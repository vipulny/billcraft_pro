'use strict';
// Fit small signed sums of known numerical features. No executable expressions
// or customer values enter storage. A trained prediction never authorizes a write.
(function(global){
  // Transient calculations only. Persistent learning belongs to the admin database.
  const sessionLearning = global.billCraftModelCache ??= new Map();
  const specifications={
    'preview_employee_pf.contribution':r=>[[r.monthlySalary,r.rate,r.monthlySalary*r.rate/100],r.contribution],
    'preview_payroll.net':r=>{const p=r.payroll;return [[p.gross,p.salaryTds,p.pfDeduction,p.otherDeductions],p.net];},
    'preview_tds.gross':r=>[[r.taxable,r.gstAmount],r.gross],
    'preview_tds.netPayable':r=>[[r.gross,r.result.amount],r.netPayable],
    'preview_supplier_return.taxable':r=>{const p=r.calculation;return [[p.quantity,p.unitRate,p.quantity*p.unitRate],p.taxable];},
    'preview_supplier_return.gst':r=>{const p=r.calculation;return [[p.taxable,p.gstRate,p.taxable*p.gstRate/100],p.gst];},
    'preview_supplier_return.refund':r=>[[r.calculation.taxable,r.calculation.gst],r.calculation.refund],
    'preview_gst_note_return.refund':r=>{const p=r.preview;return [[p.netTaxable,p.netCgst,p.netSgst,p.netIgst],p.refund];},
    'preview_gst_note_return.deduction':r=>[[r.preview.total,r.preview.refund],r.preview.deduction],
    'get_loan_summary.total':r=>[[r.loans.activeTotals.principal,r.loans.activeTotals.interest],r.loans.activeTotals.total]
  };
  const candidates=new Map();
  // Dispatch only the heads used by this action, including multi-output returns.
  const heads=new Map();
  for(const pair of Object.entries(specifications)){
    const action=pair[0].split('.')[0];
    if(!heads.has(action))heads.set(action,[]);
    heads.get(action).push(pair);
  }
  function pool(n){
    if(!candidates.has(n)){
      let rows=[[]];
      for(let i=0;i<n;i++)rows=rows.flatMap(row=>[-1,0,1].map(v=>[...row,v]));
      candidates.set(n,rows);
    }
    return candidates.get(n);
  }
  const valid=n=>Number.isFinite(n)&&Math.abs(n)<1e11;
  const cents=n=>Math.sign(n)*Math.round((Math.abs(n)+Number.EPSILON*Math.max(1,Math.abs(n)))*100);
  function prediction(x,w){
    const y=w.reduce((v,k,i)=>v+k*x[i],0);
    return cents(y);
  }
  function observe(state,action,response,train=true){
    const outcomes=[];
    for(const [key,extract] of heads.get(action)||[]){
      let x,y;
      try{[x,y]=extract(response);}catch{continue;}
      if(!x.every(valid)||!valid(y))continue;
      const options=pool(x.length);
      const row=state[key]??={loss:Array(options.length).fill(0),n:0,hits:0,errors:0,streak:0};
      const selected=options[row.choice];
      const predicted=selected?prediction(x,selected):null;
      const target=cents(y);
      const match=predicted===target;
      outcomes.push({key,predicted,match});
      if(!train)continue;
      if(selected){
        row[match?'hits':'errors']++;
        row.streak=match?row.streak+1:0;
      }
      options.forEach((w,i)=>{row.loss[i]=.98*row.loss[i]+Number(prediction(x,w)!==target);});
      row.n++;
      const best=Math.min(...row.loss);
      const winner=row.loss.indexOf(best);
      if(row.choice!==winner)row.streak=0;
      row.choice=row.loss.lastIndexOf(best)===winner?winner:-1;
    }
    return outcomes;
  }
  function create(){
    let scope,state;
    const key=s=>'bc.amount.v1.'+s;
    function select(s){
      if(scope===s&&state)return;
      scope=s;
      const seed=global.BillCraftAmountSeed;
      state=JSON.parse(JSON.stringify(seed));
      try{
        const saved=JSON.parse(sessionLearning.get(key(s)));
        for(const [name,r] of Object.entries(saved||{})){
          if(!Object.hasOwn(seed,name)||!Array.isArray(r.loss)||r.loss.length!==seed[name].loss.length)continue;
          if(!r.loss.every(v=>Number.isFinite(v)&&v>=0&&v<=51)||!Number.isInteger(r.choice)||r.choice< -1||r.choice>=r.loss.length)continue;
          if(['n','hits','errors','streak'].every(k=>Number.isSafeInteger(r[k])&&r[k]>=0))state[name]=r;
        }
      }catch{}
    }
    function learn(s,action,result){
      if(result?.ok!==true||result.localEstimate)return;
      if(action==='save_payroll')action='preview_payroll';
      if(!heads.has(action))return;
      select(s);
      const checked=observe(state,action,result);
      if(checked.length)try{sessionLearning.set(key(s),JSON.stringify(state));global.BillCraftMicroAI?.queueModel?.(key(s));}catch{}
      return checked;
    }
    function pf(s,salary,rate){
      select(s);
      const r=state['preview_employee_pf.contribution'];
      if(!r||r.streak<24||!valid(salary)||!valid(rate)||rate<0||rate>100||salary<0)return null;
      const w=pool(3)[r.choice];
      if(!w)return null;
      const result=prediction([salary,rate,salary*rate/100],w);
      return result===Math.round(salary*rate)?result/100:null;
    }
    function report(s){
      select(s);
      const rows=Object.values(state);
      const totalHits=rows.reduce((sum,r)=>sum+Math.max(0,r.hits||0),0);
      const totalChecks=rows.reduce((sum,r)=>sum+Math.max(0,(r.hits||0)+(r.errors||0)),0);
      return {heads:rows.length,ready:rows.filter(r=>r.streak>=24).length,
        live:Object.entries(state).reduce((sum,[k,r])=>sum+Math.max(0,r.n-global.BillCraftAmountSeed[k].n),0),
        misses:Object.entries(state).reduce((sum,[k,r])=>sum+Math.max(0,r.errors-global.BillCraftAmountSeed[k].errors),0),
        accuracyPct:totalChecks>0?Math.round(totalHits*1000/totalChecks)/10:null};
    }
    function invalidate(s){
      if(scope===s)state=null;
      try{sessionLearning.delete(key(s));}catch{}
    }
    return {learn,pf,report,invalidate};
  }
  global.BillCraftAmountLearning={observe,create};
})(typeof window==='undefined'?globalThis:window);
