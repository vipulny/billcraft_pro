'use strict';
// Online rule selection, never a posting engine. Persist only rule IDs and counts.
(function(global){
  // Transient calculations only. Persistent learning belongs to the admin database.
  const sessionLearning = global.billCraftModelCache ??= new Map();
  const money=n=>Math.sign(n)*Math.round((Math.abs(n)+Number.EPSILON)*100)/100;
  const valid=n=>typeof n==='number' && Number.isFinite(n) && Math.abs(n)<1e12;
  const token=s=>typeof s==='string' && /^[a-zA-Z][a-zA-Z0-9_]{0,63}$/.test(s);
  const fields=new Set(('qty ret net rate disc gst amount tax total taxable gross netPayable base price cost sale buy opening closing balance paid due principal interest debit credit income expenses profit revenue sales purchases outputGst inputGst cgst sgst igst cgstAmount sgstAmount igstAmount gstAmount tdsAmount discountAmount discount salary basic hra grossSalary netSalary deductions employeePf employerPf depreciation value stock stockValue quantity unitCost unitPrice pending outstanding amountDue amountAfterTds tds194qAmount rawTotal roundOff').split(' '));
  const sections=new Set('result results summary totals records items lines data metrics pnl gst payroll assets tds ledger balances rows entries report calculation transaction invoice purchase payment employee products customers suppliers expenses payments invoices purchases stock recordsByType'.split(' '));
  function numeric(obj){
    const out={};
    for(const k of fields){
      let n=obj?.[k];
      if(typeof n==='string' && /^-?\d+(?:\.\d+)?$/.test(n)) n=Number(n);
      if(valid(n)) out[k]=n;
    }
    return out;
  }

  function create(canStudy=()=>true,sharedHint=()=>null){
    let scope='',model=new Map(),timer=null;
    // Only in-memory diversity checks. A replay of one bill cannot qualify a rule.
    const last=new Map();
    function flush(){
      clearTimeout(timer);
      timer=null;
      if(!scope)return;
      const key='bc.rules.v1.'+scope;
      sessionLearning.set(key,JSON.stringify([...model]));
      global.BillCraftMicroAI?.queueModel?.(key);
    }
    function select(key){
      if(scope===key) return;
      stopStudy();
      if(timer) flush();
      scope=key;
      last.clear();
      model=new Map();
      try {
        const saved=JSON.parse(sessionLearning.get('bc.rules.v1.'+scope));
        if(Array.isArray(saved)) model=new Map(saved.slice(-500));
      } catch {}
    }
    function put(id,row){
      model.delete(id);
      model.set(id,row);
      if(model.size>500){
        const oldest=model.keys().next().value;
        model.delete(oldest);
        last.delete(oldest);
      }
    }
    function sample(id,actual,guesses){
      if(!valid(actual)) return;
      const seen=last.get(id)||new Set();

      const prev=model.get(id);
      const available=k=>Object.hasOwn(guesses,k) && valid(guesses[k]);
      // A learned rule only needs its surviving inputs. Avoid scanning the full pool again.
      // A shared candidate must match this book's server output. It inherits no streak.
      const hint=!prev && sharedHint(scope,id);
      const rounded=money(actual);
      const same=k=>Math.abs(money(guesses[k])-rounded)<0.00001;
      const pool=prev?.rules?.length ? prev.rules : Object.keys(guesses).filter(available);
      // Rank the shared suggestion first, but keep competing formulas until local evidence separates them.
      const index=hint ? pool.indexOf(hint) : -1;
      if(index>0)pool.unshift(...pool.splice(index,1));
      if(!pool.length || (prev?.rules?.length && !pool.every(available))) return;
      // An already seen amount cannot raise confidence. It can still disprove a rule.
      if(seen.has(actual) && pool.every(same)) return;
      const rules=pool.filter(same);
      if(!prev && rules.length>16) return;
      seen.add(actual);
      if(seen.size>32) seen.delete(seen.values().next().value);
      last.set(id,seen);
      // Score the previously selected formula before seeing which candidates survive.
      const testing=prev?.rules?.length===1 && prev.samples>=3;
      const misses=(prev?.misses||0)+(testing && !same(pool[0])?1:0);
      const passed=(prev?.passed||0)+(testing && same(pool[0])?1:0);
      const streak=testing && same(pool[0]) ? (prev.streak||0)+1 : 0;
      const samples=rules.length ? (prev?.samples||0)+1 : 0;
      put(id,{rules,samples,passed,misses,streak});
    }
    // Ask about returned fields only. Queue numeric snapshots in RAM, never payloads.
    const pending=[];
    let scheduled=false,generation=0;
    function stopStudy(){
      checkpoint=null;
      generation++;
      pending.length=0;
      scheduled=false;
    }
    function solve({id,n,target}){
      const keys=Object.keys(n).filter(k=>k!==target);
      const prev=model.get(id), guesses={};
      // Start with simple identities. Expand the search when these cannot explain a row.
      for(let i=0;i<keys.length;i++) for(let j=i+1;j<keys.length;j++){
        const a=keys[i],b=keys[j],x=n[a],y=n[b];
        guesses[a+' + '+b]=x+y;
        guesses[a+' - '+b]=x-y;
        guesses[b+' - '+a]=y-x;
        guesses[a+' × '+b]=x*y;
        guesses[a+' × '+b+' / 100']=x*y/100;
      }
      const expand=prev?.expanded || (prev && !prev.rules.length);
      if(expand){
        for(const a of keys) for(const b of keys) for(const c of keys){
          if(a===b || a===c || b===c) continue;
          if(b<c) guesses[a+' - '+b+' - '+c]=n[a]-n[b]-n[c];
          if(a<b){
            guesses[a+' + '+b+' - '+c]=n[a]+n[b]-n[c];
            guesses[a+' × '+b+' - '+c]=n[a]*n[b]-n[c];
            if(b<c) guesses[a+' + '+b+' + '+c]=n[a]+n[b]+n[c];
          }
        }
      }
      sample(id,n[target],guesses);
      const row=model.get(id);
      if(row && row!==prev) row.expanded=!!expand;
    }
    function schedule(){
      if(scheduled || !pending.length) return;
      scheduled=true;
      const ticket=generation;
      const run=()=>{
        if(ticket!==generation) return;
        scheduled=false;
        if(!canStudy(scope)) return stopStudy();
        // Revisit failed questions first, then distinguish competing explanations.
        const priority=q=>{
          const r=model.get(q.id);
          return !r?2:!r.rules.length?4:r.rules.length>1?3:r.streak<5?2:1;
        };
        for(let i=0;i<3 && pending.length;i++){
          let best=0;
          for(let j=1;j<pending.length;j++) if(priority(pending[j])>priority(pending[best])) best=j;
          solve(pending.splice(best,1)[0]);
        }
        if(!timer) timer=setTimeout(flush,1500);
        schedule();
      };
      if(global.requestIdleCallback) global.requestIdleCallback(run,{timeout:1200});
      else setTimeout(run,32);
    }
    function ask(name,n){
      const keys=Object.keys(n);
      if(keys.length<3 || keys.length>9) return;
      for(const target of keys){
        if(pending.length>=72) break;
        if(!/^(total|balance|profit|net|due|outstanding|tax|stockValue|gross|netSalary|amount|netPayable|closing|pending|amountDue|amountAfterTds|taxable|rawTotal|gstAmount)$/.test(target)) continue;
        const id=name+'.study.'+target;
        if(n[target]!==0 || model.has(id)) pending.push({id,n,target});
      }
      schedule();
    }
    // A verified column sum is an in-memory checkpoint, never a posting amount.
    let checkpoint=null;
    const cents=n=>Math.round(n*100);
    function signature(item){
      if(!item || item.pid || item.productId || item.batchId || item.batchNote) return null;
      const {qty,ret=0,rate,disc=0,gst=0}=item;
      if(![qty,ret,rate,disc,gst].every(valid) || qty<=0 || ret<0 || ret>qty ||
          rate<0 || disc<0 || disc>100 || gst<0 || gst>100 || qty*rate>1e9) return null;
      return [qty,ret,rate,disc,gst].join('/');
    }
    function columns(input,t,prefix){
      checkpoint=null;
      if(input.invType!=='Tax Invoice' || input.rcm==='Yes' || t.rcm==='Yes' ||
          input.transportChargeApplied==='Yes' || input.items.length<2 ||
          input.items.length>1000 || input.items.length!==t.lines.length) return;
      const keys=input.items.map(signature);
      if(keys.includes(null) || t.lines.some((l,i)=>signature(l)!==keys[i])) return;
      const sums={};
      for(const field of ['taxable','tax','total']){
        if(!t.lines.every(l=>valid(l[field]) && money(l[field])===l[field])) return;
        const sum=t.lines.reduce((n,l)=>n+cents(l[field]),0);
        if(!Number.isSafeInteger(sum)) return;
        sums['SUM('+field+')']=sum/100;
      }
      for(const target of ['taxable','gst','rawTotal'])
        sample(prefix+'.columns.'+target,t[target],sums);
      if(valid(t.rawTotal) && t.rawTotal===sums['SUM(total)']){
        checkpoint={prefix,keys,values:t.lines.map(l=>cents(l.total)),raw:cents(t.rawTotal),place:input.place};
      }
    }
    function estimateChanges(key,items,place){
      select(key);
      const old=checkpoint;
      if(!old || old.place!==place || !Array.isArray(items) || !items.length || items.length>1000 ||
         !supported(key,old.prefix+'.columns.rawTotal','SUM(total)')) return null;
      let raw=old.raw, reused=0;
      // Compare every input signature, including edits outside the focused row.
      for(let i=0;i<Math.max(items.length,old.keys.length);i++){
        if(i>=items.length){ raw-=old.values[i]; continue; }
        const k=signature(items[i]);
        if(!k) return null;
        if(k===old.keys[i]){ reused++; continue; }
        const amount=lineEstimate(key,items[i],old.prefix);
        if(amount===null) return null;
        raw+=cents(amount)-(old.values[i]||0);
      }
      return reused && Number.isSafeInteger(raw) && valid(raw/100) ? {rawTotal:raw/100,reused} : null;
    }
    function invoice(id,input,t){
      if(!Array.isArray(input?.items) || !Array.isArray(t?.lines)) return;
      // Allocation can split one requested item across multiple stock batches.
      // Keep returned-line relations separate from raw request predictions.
      const allocated=input.allocateFifo!==false && (t.lines.some(line=>line?.batchId || line?.batchNote) || input.items.length!==t.lines.length);
      if(!allocated && input.items.length!==t.lines.length) return;
      const interstate=Boolean(t.isInter);
      const prefix=id+(allocated?'.fifoLineRelation':'.input')+(interstate?'.inter':'.local')+(input.invType==='Bill of Supply'?'.supply':'');
      if(!allocated) columns(input,t,prefix);
      for(let i=0;i<Math.min(40,t.lines.length);i++){
        const x=numeric(allocated?t.lines[i]:input.items[i]), y=numeric(t.lines[i]);
        const {qty,rate,ret=0,disc=0,gst=0}=x;
        if(!valid(qty)||!valid(rate)) continue;
        const net=qty-ret, base=money(net*rate*(1-disc/100)), tax=money(base*gst/100);
        sample(prefix+'.net',y.net,{'qty':qty,'qty - ret':net});
        sample(prefix+'.taxable',y.taxable,{'qty × rate':qty*rate,'(qty - ret) × rate':net*rate,
          '(qty - ret) × rate × (1 - disc/100)':base,'qty × rate × (1 - disc/100)':qty*rate*(1-disc/100)});
        sample(prefix+'.tax',y.tax,{'base × GST/100':tax,'inclusive GST':base*gst/(100+gst),'exempt':0});
        sample(prefix+'.total',y.total,{'base':base,'base + GST':base+tax,'base - GST':base-tax});
        for(const k of ['cgstAmount','sgstAmount','igstAmount'])
          sample(prefix+'.'+k,y[k],{'zero':0,'full tax':tax,'rounded half':money(tax/2),'remaining half':tax-money(tax/2)});
      }
      const h=id+'.relation'+(t.rcm==='Yes'?'.rcm':'.regular');
      sample(h+'.rawTotal',t.rawTotal,{'taxable':t.taxable,'taxable + GST':t.taxable+t.gst});
      sample(h+'.total',t.total,{'nearest rupee':Math.round(t.rawTotal),'floor':Math.floor(t.rawTotal),'ceiling':Math.ceil(t.rawTotal),'raw':t.rawTotal});
      sample(h+'.amountAfterTds',t.amountAfterTds,{'total':t.total,'total - TDS':Math.max(0,t.total-t.tds194qAmount)});
    }
    function learn(key,action,payload,result,steps){
      if(!token(action)||!result?.ok) return;
      select(key);
      const subtype=payload?.calculation?.operation || payload?.collection || payload?.transaction?.category;
      if(action==='mcp_call' && !/^(db[.](paginate|search|record)|calc[.]split_summary)$/.test(payload.tool)) return;
      const id=action+(action==='mcp_call'?'.'+payload.tool:token(subtype)?'.'+subtype:'');
      // Learn ordered business paths and test the previously most frequent path.
      const path=Array.isArray(steps)?steps.filter(token).slice(0,40).join(' → '):'';
      if(path){
        const k=id+'/workflow', row=model.get(k)||{paths:[],tested:0,correct:0};
        if(row.paths.length){
          row.tested++;
          if(row.paths[0].path===path) row.correct++;
        }
        let entry=row.paths.find(r=>r.path===path);
        if(!entry){
          if(row.paths.length===4) row.paths.pop();
          entry={path,count:0};row.paths.push(entry);
        }
        entry.count++;
        row.paths.sort((a,b)=>b.count-a.count);
        row.paths.length=Math.min(4,row.paths.length);
        put(k,row);
      }
      if(action==='preview_employee_pf' && valid(result.monthlySalary) && valid(result.rate)
          && payload.preview?.rate===result.rate && valid(result.contribution)){
        const salary=result.monthlySalary,rate=result.rate;
        sample('preview_employee_pf.contribution',result.contribution,{
          'salary × rate / 100':Math.round(salary*rate)/100,
          'salary × rate':salary*rate,'fixed rate':rate,'whole rupee':Math.round(salary*rate/100)
        });
      }
      if(action==='calculate_invoice'){ checkpoint=null; invoice(id,payload.invoice,result.totals); }
      if(action==='preview_tds'){
        sample(id+'.gross',result.gross,{'taxable':result.taxable,'taxable + GST':result.taxable+result.gstAmount});
        sample(id+'.netPayable',result.netPayable,{'gross':result.gross,'gross - withholding':Math.max(0,result.gross-result.result?.amount)});
      }
      // Discover arithmetic relationships for other numeric response schemas.
      // These are output identities, not predictions from raw transaction input.
      let budget=24;
      function discover(name,numbers,outputs,inputsOnly){
        const keys=Object.keys(numbers).slice(0,12);
        for(const target of Object.keys(outputs)){
          if(!inputsOnly && !['total','balance','profit','net','due','outstanding','tax','stockValue','gross','netSalary','amount'].includes(target)) continue;
          if(keys.length<(inputsOnly?2:3) || (inputsOnly && target in numbers)) continue;

          const guesses={};
          for(let i=0;i<keys.length;i++) for(let j=i+1;j<keys.length;j++){
            const a=keys[i],b=keys[j];
            if(a===target||b===target) continue;
            const x=numbers[a],y=numbers[b];
            guesses[a+' + '+b]=x+y;
            guesses[a+' - '+b]=x-y;
            guesses[b+' - '+a]=y-x;
            guesses[a+' × '+b]=x*y;
            guesses[a+' × '+b+' / 100']=x*y/100;
          }
          if(outputs[target]!==0 || model.has(name+'.'+target)) sample(name+'.'+target,outputs[target],guesses);
        }
      }
      const inputs=numeric(payload.calculation||payload.transaction||payload.invoice||payload);
      function visit(obj,name,depth){
        if(!obj || typeof obj!=='object' || depth>4 || budget--<=0) return;
        if(Array.isArray(obj)){
          for(let i=0;i<Math.min(obj.length,6) && budget>0;i++) visit(obj[i],name,depth+1);
          return;
        }
        const numbers=numeric(obj);
        ask(name,numbers);
        discover(name,numbers,numbers,false);
        if(depth<=1) discover(name.replace('.relation','.input'),inputs,numbers,true);
        for(const section of sections) if(obj[section] && budget>0) visit(obj[section],name+'.'+section,depth+1);
      }
      visit(result,id+'.relation',0);
      if(!timer) timer=setTimeout(flush,1500);
    }
    function report(key){
      select(key);
      return [...model].reverse().map(([id,r])=>r.paths ?
        {id,rule:r.paths[0].path,passed:r.correct,tests:r.tested,status:'workflow'} :
        {id,rule:r.rules.length===1?r.rules[0]:'',passed:r.passed,tests:r.passed+r.misses,
          status:r.rules.length===1 && r.streak>=5?'supported':r.rules.length?'learning':'unresolved'});
    }
    // Only these reviewed, side-effect-free estimates can leave shadow mode.
    // No expression stored in browser storage is evaluated as code.
    function supported(key,id,rule){
      select(key);
      const row=model.get(id);
      return row?.rules?.length===1 && row.rules[0]===rule && row.streak>=5;
    }
    function pfReady(key){
      return supported(key,'preview_employee_pf.contribution','salary × rate / 100');
    }
    function auditInterval(key){
      if(!pfReady(key)) return 0;
      const evidence=model.get('preview_employee_pf.contribution');
      // Longer verified runs earn fewer API probes. Past failures shorten the run.
      return Math.max(1,Math.min(12,Math.floor(evidence.streak/(1+evidence.misses))));
    }
    function lineEstimate(key,item,requiredPrefix){
      if(!item || item.pid || item.productId || item.batchId) return null;
      const {qty,rate,disc=0,ret=0,gst=0}=item;
      if(![qty,rate,disc,ret,gst].every(valid) || qty<=0 || ret<0 || ret>qty ||
          rate<0 || disc<0 || disc>100 || gst<0 || gst>100 || qty*rate>1e9) return null;
      const ready=['local','inter'].some(zone=>{
        const prefix='calculate_invoice.input.'+zone;
        if(requiredPrefix && requiredPrefix!==prefix) return false;
        return supported(key,prefix+'.taxable','(qty - ret) × rate × (1 - disc/100)') &&
          supported(key,prefix+'.tax','base × GST/100') && supported(key,prefix+'.total','base + GST');
      });
      if(!ready) return null;
      const base=money((qty-ret)*rate*(1-disc/100));
      return money(base+money(base*gst/100));
    }
    // Learn the combination rule from disjoint SQL subtotals and the server rollup.
    // Compare integer ten-thousandths so small discrepancies invalidate a prediction.
    function learnParts(key,plan,report){
      const parts=report?.parts;
      if(!Array.isArray(parts) || parts.length<2 || parts.length>8 ||
          !['invoices','payments','expenses','purchases'].includes(plan.collection)) return false;
      const units=v=>typeof v==='string' && /^-?\d+\.\d{4}$/.test(v)?Number(v.replace('.','')):NaN;
      const values=parts.map(units),actual=units(report.rows?.[0]?.[1]);
      if(!valid(actual) || !values.every(valid)) return false;
      select(key);
      const id='report.'+plan.collection+'.columns.'+plan.field;
      const sum=values.reduce((a,b)=>a+b,0);
      const verified=supported(key,id,'SUM(parts)') && sum===actual;
      sample(id,actual,{'SUM(parts)':sum,'MAX(parts)':Math.max(...values),
        'MIN(parts)':Math.min(...values),'AVG(parts)':sum/values.length});
      if(!timer) timer=setTimeout(flush,1500);
      return verified;
    }
    function invalidate(key){
      select(key);
      stopStudy();
      clearTimeout(timer);timer=null;
      model.clear();last.clear();
      try{sessionLearning.delete('bc.rules.v1.'+key);}catch{}
    }
    return {learn,learnParts,report,flush,flushPending(){if(timer)flush();},stopStudy,reload(key){invalidate(key);scope="";},invalidate,pfReady,auditInterval,lineEstimate,estimateChanges};
  }
  global.BillCraftBusinessLearning={create};
})(typeof window==='undefined'?globalThis:window);
