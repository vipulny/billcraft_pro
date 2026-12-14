<?php
if(PHP_SAPI!=='cli')exit;
?><!doctype html><body>RUNNING<script>window.onerror=(m,u,l)=>document.body.textContent='FAIL '+l+' '+m</script><script>
(async()=>{
 const check=(ok,msg)=>{if(!ok)throw Error(msg)};
 const guard=<?=json_encode(file_get_contents(__DIR__.'/../bill/screen-privacy.js'),JSON_HEX_TAG)?>;
 const devices={getDisplayMedia(){throw Error('Capture dispatched')}};
 let stopped=false,started=false;
 class Recorder{start(){started=true}}
 new Function('window','navigator',guard)({MediaRecorder:Recorder},{mediaDevices:devices});
 await devices.getDisplayMedia().then(()=>check(false,'Screen capture allowed'),e=>check(e.name==='NotAllowedError','Capture guard failed'));
 const recorder=new Recorder();
 const display=new EventTarget();
 Object.assign(display,{readyState:'live',getSettings:()=>({displaySurface:'monitor'}),stop:()=>{stopped=true}});
 recorder.stream={getVideoTracks:()=>[display]};
 try{recorder.start()}catch(e){check(e.name==='NotAllowedError','Unexpected recording error')}
 check(stopped&&!started,'Screen recorder started');
 recorder.stream={getVideoTracks:()=>[]};recorder.start();check(started,'Unrelated media blocked');
 const lock=document.querySelector('dialog[data-bc-capture]');
 const exit=lock.querySelector('button');
 const data=document.body.appendChild(document.createElement('section'));
 check(exit.disabled&&getComputedStyle(data).filter.includes('blur'),'Active screen data visible');
 exit.click();
 check(lock.open&&!lock.dispatchEvent(new Event('cancel',{cancelable:true})),'Lock dismissed during sharing');
 display.readyState='ended';display.dispatchEvent(new Event('ended'));
 check(!exit.disabled&&lock.open,'Track end not recognized');
 exit.click();
 check(getComputedStyle(data).filter==='none','Screen remained blurred');
 document.dispatchEvent(new KeyboardEvent('keydown',{ctrlKey:true,altKey:true,code:'KeyP'}));
 check(document.documentElement.classList.contains('bc-screen-lock'),'Manual lock failed');
 document.querySelector('dialog[data-bc-capture] button').click();
 const source=<?=json_encode(file_get_contents(__DIR__.'/../bill/human-access.js'))?>;
 for(const file of <?=json_encode(array_map('file_get_contents',[__DIR__.'/../bill/billcraft.js',__DIR__.'/../bill/sw.js']),JSON_HEX_TAG)?>)new Function(file);
 let sent=0, challenges=0,verified=false,deny=false;
 const mock=async(url,init)=>{
   const {action}=JSON.parse(init.body);
   if(action==='captcha_challenge'){
     challenges++;return Response.json({ok:true,challengeId:'demo',imageDataUrl:'data:image/png;base64,AA=='});
   }
   if(action==='human_verify'){verified=true;return Response.json({ok:true})}
   sent++;
   if(deny)return Response.json({ok:false},{status:403});
   return verified?Response.json({ok:true}):Response.json({ok:false},{status:428,headers:{
    'X-BillCraft-Human':'required','X-BillCraft-Session-Key':'demo','X-BillCraft-CSRF-Token':'csrf'}});
 };
 const env={};
 const init=new Function('window','navigator','fetch','sessionStorage',source);
 const storage={getItem:()=>null};
 init(env,{webdriver:true},mock,storage);
 const send=()=>env.billCraftHumanFetch('mock',{body:JSON.stringify({action:'test'}),headers:{}});
 init(env,{webdriver:true},async(url,init)=>{
   check(new Headers(init.headers).get('X-BillCraft-Automation')==='1','Missing automation signal');
   return new Response(null,{status:403});
 },storage);
 check((await send()).status===403,'Server denial ignored');
 init(env,{webdriver:false},mock,storage);
 const responses=Promise.all([send(),send()]);
 await new Promise(r=>setTimeout(r,50));
 check(document.querySelectorAll('dialog').length===1 && challenges===1,'Multiple prompts');
 check(getComputedStyle(document.querySelector('dialog'),'::backdrop').backgroundColor==='rgb(16, 35, 49)','Page not masked');
 document.querySelector('#human-code').value='ABC123';
 document.querySelector('dialog form').requestSubmit();
 check((await responses).every(r=>r.ok)&&sent===4,'Resume failed');
 deny=true;
 check((await send()).status===403&&sent===5,'Unexpected retry');
 deny=false;verified=false;
 const cancel=send();
 await new Promise(r=>setTimeout(r,40));
 document.querySelector('dialog button:last-child').click();
 await cancel.then(()=>{throw Error('Cancelled request continued')},()=>check(sent===6,'Cancel replay'));
 document.body.textContent='PASS syntax, automation signal, single prompt, continuation, cancellation and denial';
})().catch(e=>document.body.textContent='FAIL '+e.message)
</script>
