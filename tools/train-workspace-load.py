"""Train a bounded slow-read predictor and refresh only the BCAI manifest."""
import json, math, random, struct, zlib
from pathlib import Path

root = Path(__file__).resolve().parents[1] / 'bill'
rng = random.Random(712)
weights = [0.] * 4
# Synthetic latency scenarios, not a concurrency benchmark. Units are seconds.
for step in range(24000):
    congestion = rng.random()
    read, save, page = [min(1,max(0,congestion+rng.gauss(0,sigma))) for sigma in (.12,.28,.32)]
    x = [1,read,save,page]
    slow = congestion + rng.gauss(0,.15) >= .55
    predicted = 1/(1+math.exp(-sum(a*b for a,b in zip(weights,x))))
    for i in range(4):
        weights[i] += .06/(1+step/8000)*(slow-predicted)*x[i]
model = dict(v=1, weights=[round(w,6) for w in weights], synthetic=step+1, live=0)
print(model)
(root/'workspace-load.json').write_text(json.dumps(model)+'\n')
path = root/'training/pretrained-all-ai.bcai'
archive = path.read_bytes()
magic = b'BCAI-PLAIN-2\n'
if not archive.startswith(magic):
    raise ValueError('Expected BCAI v2')
start = len(magic)+4
end = start+struct.unpack_from('>I',archive,len(magic))[0]
manifest = json.loads(zlib.decompress(archive[start:end],-15))
shared = manifest.setdefault('browserLearning',{})
if isinstance(shared,list) and not shared:
    shared = manifest['browserLearning'] = {}
if shared.get('workload',{}).get('live'):
    raise ValueError('Preserve live learning in this archive')
shared['workload'] = model
compressor = zlib.compressobj(5,zlib.DEFLATED,-15)
frame = compressor.compress(json.dumps(manifest,ensure_ascii=False,separators=(',',':')).encode())+compressor.flush()
path.write_bytes(magic+struct.pack('>I',len(frame))+frame+archive[end:])
