const test=require('node:test');
const assert=require('node:assert/strict');
const vm=require('node:vm');
const source=require('node:fs').readFileSync(require('node:path').join(__dirname,'../bill/ai-browser-transfer.js'),'utf8');
test('browser learning backup is plain JSON, scoped and leaves session data alone',async()=>{
  const store=new Map(),file={},save={},load={},status={};
  const vaultBtn={onclick:null},vaultInput={files:[],onchange:null};
  let click,blob,shown=0;
  const panel={isConnected:true,after(){},querySelectorAll:s=>s==='input'?[file]:[save,load],querySelector:()=>status};
  const vault={isConnected:true,querySelectorAll:()=>[vaultBtn],querySelector:s=>s.includes('data-input')?vaultInput:vaultBtn};
  let created=0;
  const ctx={Blob,URL:{createObjectURL:b=>{blob=b;return 'blob:fixture'},revokeObjectURL(){}},setTimeout(){},
    mysqlDatabaseName:'old',getActiveFY:()=> 'FY 2026-27',databaseAuthenticated:true,billCraftLoggingOut:false,
    currentAccountRole:'read',currentAccountEmail:'owner@example.invalid',confirm:()=>true,
    localStorage:{getItem:k=>store.get(k)??null,setItem:(k,v)=>store.set(k,v),removeItem:k=>store.delete(k)},
    document:{
      addEventListener:(_,handler)=>{click=()=>handler({target:{closest:()=>true}})},
      getElementById:id=>id==='microTitle'?{after:()=>shown++}:null,
      createElement:t=>t==='details'?(created++%2===0?panel:vault):{click(){}}
    }};
  ctx.window=ctx;
  vm.runInNewContext(source,ctx);
  click();assert.equal(shown,0);
  ctx.currentAccountRole='admin';
  const key=()=> 'bc.rules.v1.'+JSON.stringify([ctx.mysqlDatabaseName,ctx.getActiveFY(),'admin',ctx.currentAccountEmail]);
  store.set(key(),'[["example",5]]');store.set('session','private');
  click();await save.onclick();
  assert.ok(blob);
  const jsonText=await blob.text();
  assert.ok(jsonText.includes('"plain":true') && jsonText.includes('example'));
  store.clear();ctx.mysqlDatabaseName='new';click();
  file.files=[{size:jsonText.length,text:async()=>jsonText}];
  await file.onchange();
  assert.equal(store.get(key()),'[["example",5]]');
  assert.equal(store.size,1);
});
