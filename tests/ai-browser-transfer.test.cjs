const test=require('node:test');
const assert=require('node:assert/strict');
const vm=require('node:vm');
const source=require('node:fs').readFileSync(require('node:path').join(__dirname,'../bill/ai-browser-transfer.js'),'utf8');
test('browser learning backup is plain JSON, scoped and leaves session data alone',async()=>{
  const store=new Map(),file={},save={},load={},status={};
  const db={value:'old'},fy={value:'FY 2026-27'},email={value:'owner@example.invalid'};
  const panel={querySelector:s=>s.startsWith('input')?file:status,querySelectorAll:()=>[save,load]};
  let blob,shown=0;
  const elements={adminBrowserDb:db,adminBrowserFy:fy,adminBrowserEmail:email,
    adminAiBrowserHost:{append:()=>shown++}};
  const ctx={Blob,URL:{createObjectURL:b=>{blob=b;return 'blob:fixture'},revokeObjectURL(){}},setTimeout(){},
    confirm:()=>true,
    localStorage:{getItem:k=>store.get(k)??null,setItem:(k,v)=>store.set(k,v),removeItem:k=>store.delete(k)},
    document:{getElementById:id=>elements[id]||null,createElement:t=>t==='div'?panel:{click(){}}}};
  ctx.window=ctx;
  vm.runInNewContext(source,ctx);
  assert.equal(shown,0);
  elements.adminAiMindRoot={dataset:{},querySelector:()=>null,querySelectorAll:()=>[]};
  vm.runInNewContext(source,ctx);
  assert.equal(shown,1);
  const key=()=> 'bc.rules.v1.'+JSON.stringify([db.value,fy.value,'admin',email.value]);
  store.set(key(),'[["example",5]]');store.set('session','private');
  await save.onclick();
  assert.ok(blob);
  const jsonText=await blob.text();
  assert.ok(JSON.parse(jsonText).plain===true && jsonText.includes('example'));
  assert.ok(!jsonText.includes('private'));
  store.delete(key());db.value='new';
  file.files=[{size:jsonText.length,text:async()=>jsonText}];
  await file.onchange();
  assert.equal(store.get(key()),'[["example",5]]');
  assert.equal(store.get('session'),'private');
  assert.equal(store.size,2);
});
