// Admin-only AI Mind Hub & Browser AI transfer controls (runs strictly inside admin.php?tab=ai_mind).
(() => {
  'use strict';
  const prefixes=['bc_micro_ai_mem_v3:','bc.micro.options.','bc.mcp.shift.','bc.invoice.regression.v2.',
    'bc.amount.v1.','bc.rules.v1.','bc.agent.reports.v1.','bc.flow.v1.','bc.transfer.v1.','bc.chat.v1.'];

  function mountAdminBrowserTransfer(host){
    if(!host||document.getElementById('aiTransfer'))return;
    const fyEl=document.getElementById('adminBrowserFy');
    const dbEl=document.getElementById('adminBrowserDb');
    const emailEl=document.getElementById('adminBrowserEmail');
    const getScope=()=>{
      const db=(dbEl?.value||'').trim()||'billcraft_pro2026';
      const fy=(fyEl?.value||'').trim()||'FY 2026-27';
      const email=(emailEl?.value||'').trim();
      return JSON.stringify([db,fy,'admin',email]);
    };

    const panel=document.createElement('div');
    panel.id='aiTransfer';
    panel.innerHTML='<p class="muted" style="margin:0 0 8px">Export or import browser-local AI rules and chat learning from this browser as a plain unencrypted <code>.bclearn</code> file (no passphrase needed).</p>'+
      '<p style="display:flex;gap:8px;flex-wrap:wrap;margin:0 0 8px"><button type="button" class="btn sm">Export Browser AI (.bclearn)</button> <button type="button" class="btn sm">Import Browser AI (.bclearn)</button></p>'+
      '<input type="file" hidden accept=".bclearn,.json"><p role="status" class="muted" style="margin:0"></p>';
    host.append(panel);

    const file=panel.querySelector('input[type="file"]');
    const [save,load]=panel.querySelectorAll('button');
    const status=panel.querySelector('[role=status]');

    async function transfer(input){
      save.disabled=load.disabled=true;
      try{
        const start=getScope();
        const [db,fy,,account]=JSON.parse(start);
        if(!input){
          const prefixFilter=emailEl?.value?.trim()?start:null;
          let values=prefixes.map(p=>localStorage.getItem(p+start));
          let matchedScope=start;
          if(values.every(v=>v===null)&&!prefixFilter){
            // Fall back cleanly to matching any admin scope matching db+fy in this browser
            const suffix=JSON.stringify([db,fy,'admin','']).slice(0,-3);
            for(let i=0;i<localStorage.length;i++){
              const k=localStorage.key(i)||'';
              const p=prefixes.find(px=>k.startsWith(px));
              if(p&&k.slice(p.length).startsWith(suffix)){matchedScope=k.slice(p.length);break;}
            }
            values=prefixes.map(p=>localStorage.getItem(p+matchedScope));
          }
          if(values.every(v=>v===null))throw Error('No browser AI learning found in this browser for '+db+' / '+fy+'.');
          const [,mFy,,mAcc]=JSON.parse(matchedScope);
          const payload=JSON.stringify({v:2,plain:true,db,fy:mFy,account:mAcc,values},null,2);
          const link=document.createElement('a');
          link.href=URL.createObjectURL(new Blob([payload],{type:'application/json'}));
          link.download='BillCraft-browser-'+mFy+'.bclearn';
          link.click();setTimeout(()=>URL.revokeObjectURL(link.href),30000);
          status.textContent='Downloaded plain Browser AI backup ('+link.download+').';
        }else{
          if(input.size>24000000||input.size<16)throw Error('Invalid file size.');
          const text=await input.text();
          let b;
          try{b=JSON.parse(text);}catch{throw Error('Invalid or encrypted file. Export a fresh unencrypted backup.');}
          if(!b||typeof b.v!=='number'||(b.v!==2&&b.v!==1)||!Array.isArray(b.values)||b.values.length!==prefixes.length)
            throw Error('Unsupported Browser AI backup format.');
          const targetScope=emailEl?.value?.trim()?start:JSON.stringify([db,fy,'admin',b.account||account]);
          const changes=[];
          b.values.forEach((v,i)=>{
            if(v===null)return;
            if(typeof v!=='string')throw Error('Invalid learning entry.');
            JSON.parse(v);
            const k=prefixes[i]+targetScope;
            changes.push([k,v,localStorage.getItem(k)]);
          });
          if(!confirm('Restore browser AI entries into '+db+' ('+fy+')?'))return;
          const written=[];
          try{
            for(const row of changes){localStorage.setItem(row[0],row[1]);written.push(row);}
          }catch(error){
            for(const [k,,old] of written.reverse())old===null?localStorage.removeItem(k):localStorage.setItem(k,old);
            throw error;
          }
          status.textContent='Restored '+changes.length+' Browser AI sections into localStorage.';
        }
      }catch(error){status.textContent=error.message;}
      finally{save.disabled=load.disabled=false;file.value='';}
    }
    save.onclick=()=>transfer(null);
    load.onclick=()=>file.click();
    file.onchange=()=>file.files[0]?transfer(file.files[0]):undefined;
  }

  function mountAdminServerAi(){
    const root=document.getElementById('adminAiMindRoot');
    if(!root||root.dataset.mounted==='1')return;
    root.dataset.mounted='1';

    const csrf=root.dataset.csrf||'';
    const progress=document.getElementById('adminAiProgress');
    const status=document.getElementById('adminAiStatus');
    const fileIn=document.getElementById('adminAiArchiveFile');
    const btns=[...root.querySelectorAll('[data-admin-ai-btn]')];
    const setBusy=b=>{btns.forEach(x=>{x.disabled=b;});};
    const showPct=(pct,label)=>{
      const p=Math.max(0,Math.min(100,Math.round(pct)));
      if(progress){progress.hidden=false;progress.value=p;}
      if(status)status.textContent=(label?label+' ':'')+'('+p+'%)';
    };
    const newProgressId=()=>{
      const a=new Uint8Array(16);
      if(globalThis.crypto?.getRandomValues)crypto.getRandomValues(a);
      else for(let i=0;i<16;i++)a[i]=Math.floor(Math.random()*256);
      return [...a].map(b=>b.toString(16).padStart(2,'0')).join('');
    };

    async function postAdmin(action,extra={}){
      const fd=new FormData();
      fd.append('csrf_token',csrf);
      fd.append('action',action);
      for(const [k,v] of Object.entries(extra))fd.append(k,String(v));
      const res=await fetch('admin.php?tab=ai_mind',{
        method:'POST',credentials:'same-origin',
        headers:{'X-Requested-With':'fetch'},
        body:fd
      });
      return res;
    }

    async function refreshStats(){
      try{
        const res=await postAdmin('ai_master_status');
        const data=await res.json().catch(()=>null);
        if(data?.ok&&data.status){
          const s=data.status;
          const set=(id,val)=>{const el=document.getElementById(id);if(el)el.textContent=String(val);};
          set('statMasterAssets',s.assetsCount+' ('+(s.assetsCompressedBytes/1048576).toFixed(2)+' MB compressed)');
          set('statMasterExp',s.experienceCount+' (Live: '+s.liveExperienceCount+')');
          set('statMasterBrain',s.brainEpochs+' epochs · '+s.digitalSamples+' samples · '+s.digitalVerified+' verified');
          set('statMasterSec',s.securityEdges+' edges · '+s.securityAnchors+' anchors · '+s.securitySamples+' samples');
          set('statSeedFile',s.seedExists?((s.seedBytes/1048576).toFixed(2)+' MB · '+s.seedModifiedAt):'Missing');
          set('statLiveSync',s.liveSyncCount+' verified syncs'+(s.lastLiveSyncAt?' (last: '+s.lastLiveSyncAt+')':''));
        }
      }catch{}
    }

    root.querySelector('[data-admin-ai-btn="extract"]')?.addEventListener('click',async()=>{
      setBusy(true);showPct(10,'Extracting 20 MB trained seed into Admin DB...');
      try{
        const res=await postAdmin('ai_master_extract_seed');
        const data=await res.json().catch(()=>null);
        if(!res.ok||!data?.ok)throw Error(data?.error||'Seed extraction failed.');
        showPct(100,data.message||'Extracted into Admin DB');
        await refreshStats();
      }catch(e){if(progress)progress.hidden=true;if(status)status.textContent=e.message;}
      finally{setBusy(false);}
    });

    root.querySelector('[data-admin-ai-btn="sync-seed"]')?.addEventListener('click',async()=>{
      if(!confirm('Replace bill/training/pretrained-all-ai.bcai with the latest trained Master AI from Admin Database? New user accounts will receive this updated AI.'))return;
      setBusy(true);showPct(25,'Building updated ~20 MB seed from Admin DB...');
      try{
        const res=await postAdmin('ai_master_sync_seed');
        const data=await res.json().catch(()=>null);
        if(!res.ok||!data?.ok)throw Error(data?.error||'Seed replacement failed.');
        showPct(100,data.message||'Updated bill/training/pretrained-all-ai.bcai');
        await refreshStats();
      }catch(e){if(progress)progress.hidden=true;if(status)status.textContent=e.message;}
      finally{setBusy(false);}
    });

    root.querySelector('[data-admin-ai-btn="export"]')?.addEventListener('click',async()=>{
      setBusy(true);if(progress)progress.hidden=true;
      if(status)status.textContent='Compressing Master AI from Admin DB...';
      try{
        const res=await postAdmin('ai_master_export');
        if(!res.ok){
          const d=await res.json().catch(()=>null);
          throw Error(d?.error||'Master AI export failed.');
        }
        const blob=await res.blob();
        const cd=res.headers.get('Content-Disposition')||'';
        const m=/filename="?([^";]+)"?/i.exec(cd);
        const name=m&&m[1]?m[1]:'BillCraft-All-AI-Master.bcai';
        const a=document.createElement('a');
        a.href=URL.createObjectURL(blob);a.download=name;a.click();
        setTimeout(()=>URL.revokeObjectURL(a.href),30000);
        if(status)status.textContent='Downloaded '+name+' ('+(blob.size/1048576).toFixed(2)+' MB) from Admin DB.';
        await refreshStats();
      }catch(e){if(status)status.textContent=e.message;}
      finally{setBusy(false);}
    });

    const impBtn=root.querySelector('[data-admin-ai-btn="import"]');
    if(impBtn&&fileIn){
      impBtn.addEventListener('click',()=>fileIn.click());
      fileIn.addEventListener('change',async()=>{
        const f=fileIn.files?.[0];
        if(!f)return;
        setBusy(true);
        const pid=newProgressId();
        let pollTimer=null;
        let highest=0;
        const setP=(p,lbl)=>{if(p>highest)highest=p;showPct(highest,lbl);};
        setP(2,'Uploading '+f.name);
        const startPoll=()=>{
          if(pollTimer)return;
          pollTimer=setInterval(async()=>{
            try{
              const pr=await postAdmin('ai_master_progress',{importProgressId:pid});
              const pj=await pr.json().catch(()=>null);
              if(pj?.ok&&pj.progress&&typeof pj.progress.pct==='number'){
                setP(pj.progress.pct,pj.progress.stage||'Importing into Admin DB');
              }
            }catch{}
          },200);
        };
        try{
          const fd=new FormData();
          fd.append('csrf_token',csrf);
          fd.append('action','ai_master_import');
          fd.append('importProgressId',pid);
          fd.append('archiveFile',f);
          const result=await new Promise((resolve,reject)=>{
            const xhr=new XMLHttpRequest();
            xhr.open('POST','admin.php?tab=ai_mind',true);
            xhr.withCredentials=true;
            xhr.setRequestHeader('X-Requested-With','fetch');
            xhr.upload.onprogress=ev=>{
              if(!ev.lengthComputable||ev.total<=0)return;
              const p=Math.min(75,Math.round((ev.loaded/ev.total)*75));
              setP(p,p>=75?'Importing into Admin DB (no duplicates)':'Uploading AI archive');
              if(p>=75)startPoll();
            };
            xhr.upload.onload=()=>{setP(75,'Importing into Admin DB (no duplicates)');startPoll();};
            xhr.onload=()=>{
              let d=null;try{d=JSON.parse(xhr.responseText||'null');}catch{}
              resolve({ok:xhr.status>=200&&xhr.status<300,data:d});
            };
            xhr.onerror=()=>reject(Error('Network error during AI upload.'));
            xhr.send(fd);
          });
          if(!result.ok||!result.data?.ok)throw Error(result.data?.error||'Master AI import failed.');
          setP(100,result.data.message||'Imported into Admin DB cleanly');
          await refreshStats();
        }catch(e){if(progress)progress.hidden=true;if(status)status.textContent=e.message;}
        finally{if(pollTimer)clearInterval(pollTimer);fileIn.value='';setBusy(false);}
      });
    }

    mountAdminBrowserTransfer(document.getElementById('adminAiBrowserHost'));
  }

  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',mountAdminServerAi);
  else mountAdminServerAi();
})();
