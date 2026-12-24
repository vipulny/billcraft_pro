'use strict';
// A single reply per worker. Keep the parsed tree here and send one bounded
// group of array entries at a time, waiting for the receiver before continuing.
let stream;
function* packets(root, target) {
  const arrays = [];
  function detach(value,path) {
    if (!value || typeof value !== 'object') return value;
    if (Array.isArray(value) && value.length && (path.length<2 || value.length>32 || ['records','rows','rates','results'].includes(path.at(-1)))) {
      arrays.push({path,items:value});
      return [];
    }
    for (const key of Object.keys(value)) value[key]=detach(value[key],path.concat(key));
    return value;
  }
  yield {root:detach(root,[])};
  for (const {path,items} of arrays) {
    for (let i=0;i<items.length;) {
      const rows=[];
      let bytes=0;
      while (i<items.length && rows.length<256 && bytes<target) {
        const row=items[i];
        // Split nested report arrays as well as top-level records.
        const light=detach(row,path.concat(i));
        rows.push(light);
        bytes+=JSON.stringify(light).length*2;
        items[i++]=null;
      }
      yield {path,rows};
    }
  }
}
self.onmessage=async ({data})=>{
  try {
    if (data.blob) stream=packets(JSON.parse(await data.blob.text()),data.target);
    const next=stream.next();
    self.postMessage(next.done ? {done:true} : next.value);
  } catch {
    self.postMessage({failed:true});
  }
};
