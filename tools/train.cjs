// Run with node tools/train.cjs after generating the two synthetic datasets.
const fs=require('node:fs'),path=require('node:path'),vm=require('node:vm');
const {execFileSync}=require('node:child_process');
const assert=require('node:assert/strict');
const dir=path.resolve(__dirname,'../bill');
const file=name=>path.join(dir,'billcraft-micro-'+name);
const read=name=>fs.readFileSync(file(name),'utf8');
const worker=read('worker.js');
const ctx={self:{},performance};
vm.runInNewContext(worker,ctx);
const workspace=process.argv.includes('--workspace');
const samples=execFileSync(process.env.PHP_BIN||'php',[path.join(__dirname,'training-chat.php'),...(workspace?['--workspace']:[])],
  {encoding:'utf8',maxBuffer:16*1024*1024}).trim().split('\n').map(line=>JSON.parse(line));
const training=samples.filter(s=>s.split==='train'),test=samples.filter(s=>s.split==='test');
assert.equal(new Set(samples.map(s=>s.text.toLowerCase())).size,samples.length);
const counts={},total=new Map(),sizes={};
for(const {text,intent} of training){
  const map=counts[intent]??=new Map();
  sizes[intent]=(sizes[intent]||0)+1;
  for(const term of ctx.intentFeatures(text)){
    total.set(term,(total.get(term)||0)+1);
    map.set(term,(map.get(term)||0)+1);
  }
}
// Smoothed class-specific document frequency relative to the other intents.
const weights={};
for(const [intent,map] of Object.entries(counts)){
  const result=weights[intent]={};
  for(const [term,n] of map){
    if(n<Math.max(20,sizes[intent]*0.01)) continue;
    const positive=(n+2)/(sizes[intent]+4);
    const other=(total.get(term)-n+2)/(training.length-sizes[intent]+4);
    const lift=Math.log(positive/other);
    if(lift>1.1) result[term]=Number((lift*Math.sqrt(positive)).toFixed(3));
  }
}
ctx.weights=weights;
vm.runInNewContext('INTENT_WEIGHTS=weights',ctx);
const scores={};
let hits=0;
for(const {text,intent,lang} of test){
  const stats=scores[lang]??={correct:0,total:0};
  stats.total++;
  if(ctx.classifyIntent({text}).intent===intent){hits++;stats.correct++;}
}
const textModel={train:training.length,heldOut:test.length,correct:hits,byLanguage:scores,classes:Object.keys(weights).length};
console.log(textModel);
const phpBin=process.env.PHP_BIN||'php';
const {counts:domains,fields,batches}=JSON.parse(execFileSync(phpBin,[path.join(__dirname,'measure.php')]));
// Continue from the v3 page model, never from a user's MySQL profile.
const seed={epochs:164,episodesTrained:432,learningRate:0.08,latencyWeights:[-0.01633,0.03154,0.02152,0.089],pagePolicyWeights:[0.60502,-0.10294,-0.15287,0.14607]};
ctx.seed=seed;
vm.runInNewContext('workerTelemetry.brain=seed',ctx);
ctx.hydrateMemory({collectionCounts:domains});
let brain;
for(const observations of batches) brain=ctx.onlineTrainStep({observations}).brain;
brain.intentAccuracyPct=Number((100*hits/test.length).toFixed(2));
const all=batches.flat(),collections={};
const avg=list=>Number((list.reduce((sum,row)=>sum+row.elapsedMs,0)/list.length).toFixed(3));
for(const [domain,rows] of Object.entries(domains)){
  const observations=all.filter(row=>row.collection===domain);
  const emaMs=avg(observations);
  collections[domain]={rows,emaMs,samples:observations.length,accessCount:0,
    optimalPageSize:ctx.predictOptimalPageSize(domain,rows,emaMs),prefetchDepth:1,prefetchHitRate:0,optimalChunkSize:250};
}
const profile={pretrained:true,modelVersion:'billcraft-micro-ai/4.0',
 trainedOn:{database:'bill/training/billcraft_training_10mb.db',sizeBytes:10485760,sizeMB:10,
 text:'bill/training/chat_5mb.jsonl',textBytes:5242880,totalRecords:Object.values(domains).reduce((a,b)=>a+b,0),totalFieldRows:fields},
 textModel,calibration:{base:'v3',samples:all.length,backend:'SQLite read-only',epochs:batches.length},
 experienceCount:all.length,learningLevel:3,learningLabel:'Tuned',capacityTier:2,capacityLabel:'Growth',
 concurrencyLimit:4,chunkBudgetMs:350,prefetchDepth:1,maxBatchTasks:12,avgMs:avg(all),brain,
 topCollections:Object.keys(domains).sort((a,b)=>domains[b]-domains[a]).slice(0,4),collections,
 learningLog:[{at:'v4',note:all.length+' SQLite page timings. Synthetic held-out intent accuracy '+brain.intentAccuracyPct+'%.'}]};
if(workspace)profile.trainedOn.textSha256=require('node:crypto').createHash('sha256')
  .update(fs.readFileSync(path.resolve(dir,'../../billcraft-training-build/chat_5mb.jsonl'))).digest('hex');
const generated='const DEFAULT_BRAIN = '+JSON.stringify(brain,null,2)+';\nlet INTENT_WEIGHTS = '+JSON.stringify(weights,null,2)+';\n\n';
const ui=read('ai.js');
function replaceSection(source,from,to,body){
  const start=source.indexOf(from),end=source.indexOf(to);
  assert.ok(start>=0&&end>start,'Model section boundaries changed');
  const result=source.slice(0,start)+body+source.slice(end);
  new vm.Script(result);
  return result;
}
const updatedWorker=replaceSection(worker,'const DEFAULT_BRAIN','const API_MCP_BLUEPRINT',generated);
const updatedUi=replaceSection(ui,'  const BASE_PROFILE','  const CACHEABLE_READ_ACTIONS',
  '  const BASE_PROFILE = '+JSON.stringify(profile,null,2).replaceAll('\n','\n  ')+';\n\n');
fs.writeFileSync(file('worker.js'),updatedWorker);
fs.writeFileSync(file('ai.js'),updatedUi);
fs.writeFileSync(file('pretrained.json'),(JSON.stringify(profile,null,2)+'\n').replaceAll('\n','\r\n'));
