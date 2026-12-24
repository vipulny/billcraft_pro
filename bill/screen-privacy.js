'use strict';
(() => {
  // Applies to this document only. Other tabs and OS capture are not observable.
  const style=document.createElement('style');
  style.textContent='#portalCaptchaModal,#adminCaptchaModal,.bc-captcha-popup,dialog[data-bc-private]::backdrop{background:#102331!important;backdrop-filter:none!important}';
  style.textContent+=`
    html.bc-screen-lock body > :not(dialog[data-bc-capture]){filter:blur(24px)!important;pointer-events:none!important;user-select:none!important}
    dialog[data-bc-capture]::backdrop{background:rgba(8,26,39,.82);backdrop-filter:blur(24px)}
    dialog[data-bc-capture]{width:min(390px,84vw);padding:26px;border:0;border-radius:18px;background:#fff;color:#142735;font:16px/1.5 system-ui;box-shadow:0 16px 64px #05192566}
    dialog[data-bc-capture] strong{color:#10695e;font-size:12px;letter-spacing:.12em}
    dialog[data-bc-capture] h2{font:700 22px/1.25 system-ui;margin:10px 0}
    dialog[data-bc-capture] button{background:#11665e;color:white;border:0;border-radius:9px;padding:12px 18px;cursor:pointer}
    dialog[data-bc-capture] button[hidden]{display:none!important}
    @media print{html.bc-screen-lock body{visibility:hidden!important}}
  `;
  document.head.appendChild(style);
  const active=new Set();
  let panel,timer,manual=false;
  function refresh(){
    for(const track of active)if(track.readyState==='ended')active.delete(track);
    if(!panel?.isConnected)return;
    const live=active.size>0;
    const button=panel.querySelector('button');
    button.hidden=button.disabled=live;
    panel.querySelector('h2').textContent=live?'Screen recording or sharing detected':manual?'Privacy lock is on':'Screen capture blocked';
    panel.querySelector('p').textContent=live?
      'Your data is hidden. Stop screen recording or sharing to continue.':
      manual?'Keep this screen locked until you stop sharing or recording in the other app.':
      'BillCraft blocked a capture attempt. No tracked screen stream remains active. Check other apps before returning.';
    if(!live){clearInterval(timer);timer=null;}
  }
  function lock(){
    document.documentElement.classList.add('bc-screen-lock');
    if(!document.body){document.addEventListener('DOMContentLoaded',lock,{once:true});return;}
    if(!panel?.isConnected){
      panel=document.createElement('dialog');
      panel.dataset.bcCapture='';
      panel.setAttribute('aria-labelledby','bc-lock-title');
      panel.innerHTML='<strong>BILLCRAFT SECURITY</strong><h2 id="bc-lock-title"></h2><p role="status"></p><button type="button">Return to BillCraft</button>';
      panel.oncancel=e=>e.preventDefault();
      panel.querySelector('button').onclick=()=>{
        refresh();
        if(active.size)return;
        manual=false;
        panel.close();panel.remove();
        document.documentElement.classList.remove('bc-screen-lock');
      };
      document.body.appendChild(panel);
      refresh();
      panel.showModal();
    }
    refresh();
    if(active.size&&!timer)timer=setInterval(refresh,500);
  }
  document.addEventListener('keydown',e=>{
    if(e.ctrlKey&&e.altKey&&e.code==='KeyP'){
      e.preventDefault();manual=true;lock();
    }
    if(panel?.open)e.stopImmediatePropagation();
  },true);
  function blocked(tracks=[]) {
    // Manual privacy mode and normal tab switching are not recording attempts.
    const id=Array.from(crypto.getRandomValues(new Uint8Array(12)),n=>n.toString(16).padStart(2,'0')).join('');
    window.bcCaptureEvent=id;
    try { sessionStorage.setItem('bc.capture.event',id); } catch {}
    for(const track of tracks){
      active.add(track);
      track.addEventListener?.('ended',refresh,{once:true});
    }
    lock();
    for(const track of tracks){
      try{track.stop();}catch{/* Keep the lock until the browser reports ended. */}
    }
    refresh();
    return new DOMException('Screen capture is disabled on this page.','NotAllowedError');
  }
  // Fallback for browsers without display-capture Permissions Policy.
  const devices=navigator.mediaDevices;
  if(typeof devices?.getDisplayMedia==='function'){
    try{devices.getDisplayMedia=async()=>{throw blocked();};}catch{}
  }
  // Stop identified screen tracks if a display stream reaches a local recorder.
  const recorder=window.MediaRecorder?.prototype;
  if(typeof recorder?.start==='function'){
    const start=recorder.start;
    try{
      recorder.start=function(...args){
        const tracks=this.stream?.getVideoTracks()??[];
        const screen=tracks.filter(track=>track.getSettings?.().displaySurface);
        if(screen.length){
          throw blocked(screen);
        }
        return start.apply(this,args);
      };
    }catch{}
  }
  // Cover display tracks submitted for outbound WebRTC sharing as well.
  for(const [prototype,method] of [[window.RTCPeerConnection?.prototype,'addTrack'],
      [window.RTCPeerConnection?.prototype,'addTransceiver'],[window.RTCRtpSender?.prototype,'replaceTrack']]){
    const original=prototype?.[method];
    if(typeof original!=='function')continue;
    try{
      prototype[method]=function(track,...args){
        if(track?.getSettings?.().displaySurface){
          const error=blocked([track]);
          if(method==='replaceTrack')return Promise.reject(error);
          throw error;
        }
        return original.call(this,track,...args);
      };
    }catch{}
  }
})();
