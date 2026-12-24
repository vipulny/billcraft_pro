'use strict';
(() => {
  const pending = new Map();
  async function verify(url, key, csrf, reason) {
    if (!key || !csrf) throw new Error('Refresh the page to verify your session.');
    const dialog = document.createElement('dialog');
    dialog.dataset.bcPrivate='';
    dialog.setAttribute('aria-labelledby','human-title');
    dialog.style.cssText='width:min(380px,92vw);padding:24px;border:1px solid #cbd5e1;border-radius:18px;background:white;color:#162942;box-shadow:0 18px 80px #10244055;margin:auto;z-index:2147483647';
    dialog.innerHTML = '<form style="display:grid;gap:14px"><strong id="human-title" style="font-size:20px">Verify your session</strong>'+
      '<small>Stop screen sharing or recording before entering the answer. BillCraft cannot check other apps.</small>'+
      '<label for="human-code">Add the two numbers in the image and press Enter.</label>'+
      '<img alt="Addition question" style="max-width:100%;margin:auto"><input id="human-code" autocomplete="off" spellcheck="false" required inputmode="numeric" maxlength="2" pattern="[0-9]{1,2}" style="padding:12px;letter-spacing:5px;text-transform:uppercase">'+
      '<span role="alert" style="color:#a32424"></span><div style="display:flex;gap:10px;flex-wrap:wrap">'+
      '<button class="btn primary" type="submit">Verify</button><button class="btn" type="button">New image</button><button class="btn" type="button">Cancel</button></div></form>';
    const form=dialog.querySelector('form'), input=form.querySelector('input');
    const note=reason==='repeat-payment'?'A similar payment was just submitted. Cancel and check the ledger if unsure.':
      reason==='bulk-change'?'This operation changes many records. Confirm the selection before continuing.':'';
    if(note) form.querySelector('label').textContent=note+' Enter the sum to proceed.';
    const [submit,refresh,cancel]=form.querySelectorAll('button');
    const info=form.querySelector('span');
    const abort=new AbortController();
    let challengeId='', verified=false;
    let finish;
    const closed=new Promise(resolve=>{finish=resolve;});
    dialog.onclose=finish;
    const close=()=>{dialog.close();finish();};
    function apply(data){
      if(!data?.challengeId || !data.imageDataUrl?.startsWith('data:image/png;base64,'))throw Error('Could not load image.');
      challengeId=data.challengeId;
      form.querySelector('img').src=data.imageDataUrl;
      input.value=''; input.focus();
    }
    async function request(action, args){
      submit.disabled=refresh.disabled=true;
      info.textContent='';
      try{
        const res=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',signal:abort.signal,
          headers:{'Content-Type':'application/json','X-BillCraft-Session-Key':key,'X-BillCraft-CSRF-Token':csrf},
          body:JSON.stringify({action,...args})});
        const data=await res.json();
        if(!res.ok || !data.ok){
          if(data.nextChallenge)apply(data.nextChallenge);
          throw Error(data.error||'Verification failed.');
        }
        if(action==='captcha_challenge')apply(data);
        else {verified=true;close();}
      }catch(e){info.textContent=e.message;}
      finally{refresh.disabled=false;submit.disabled=!challengeId;}
    }
    refresh.onclick=()=>request('captcha_challenge',{purpose:'human_verify'});
    cancel.onclick=close;
    form.onsubmit=e=>{
      e.preventDefault();
      if(!submit.disabled)void request('human_verify',{captchaId:challengeId,captchaAnswer:input.value});
    };
    document.body.append(dialog);
    try{
      dialog.showModal();
      refresh.click();
      await closed;
      if(!verified)throw Error('Verification cancelled. The request was not sent for processing.');
    }finally{abort.abort();dialog.remove();}
  }

  window.billCraftHumanFetch=async (url,init,api=url,onWait=()=>{})=>{
    let capture=window.bcCaptureEvent;
    try { capture ||= sessionStorage.getItem('bc.capture.event'); } catch {}
    if(navigator.webdriver || capture){
      const headers=new Headers(init.headers);
      if(navigator.webdriver)headers.set('X-BillCraft-Automation','1');
      if(capture)headers.set('X-BillCraft-Capture',capture);
      init={...init,headers};
    }
    const first=await fetch(url,init);
    // Only a pre-dispatch challenge permits another submission. Never retry
    // network failures, ordinary authorization denials or unknown outcomes.
    if(first.status!==428 || first.headers.get('X-BillCraft-Human')!=='required')return first;
    const key=first.headers.get('X-BillCraft-Session-Key');
    const csrf=first.headers.get('X-BillCraft-CSRF-Token');
    const original=new Headers(init.headers).get('X-BillCraft-Session-Key');
    if(!key || (original && key!==original))return first;
    const reason=first.headers.get('X-BillCraft-Review');
    if(reason&&pending.has(key))return first;
    if(!pending.has(key))pending.set(key,verify(api,key,csrf,reason).finally(()=>pending.delete(key)));
    onWait(true);
    try{await pending.get(key);}
    catch(error){throw Object.assign(new Error(error.message),{status:428});}
    finally{onWait(false);}
    if(capture){
      if(window.bcCaptureEvent===capture)delete window.bcCaptureEvent;
      try {
        if(sessionStorage.getItem('bc.capture.event')===capture)sessionStorage.removeItem('bc.capture.event');
      } catch {}
    }
    const current=sessionStorage.getItem('billcraft.api.tabSessionKey.v1');
    if(current && current!==key)throw Error('Session changed. Please try again.');
    const headers=new Headers(init.headers);
    headers.set('X-BillCraft-Session-Key',key);
    return fetch(url,{...init,headers});
  };
})();
