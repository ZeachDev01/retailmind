const fs = require('node:fs');
const path = require('node:path');
const dir = process.argv[2] || 'docs/verification/evidence';
const file = name => fs.readFileSync(path.join(dir,name),'utf8').trim();
const stats = samples => {
  const a = [...samples].sort((a,b)=>a-b), n=a.length;
  if (!n || a.some(x=>!Number.isFinite(x))) throw Error('Expected numeric samples');
  const round = x=>+x.toFixed(2);
  return [n,round((a[Math.floor((n-1)/2)] + a[Math.floor(n/2)])/2),n>=20?round(a[Math.ceil(.95*n)-1]):''];
};
const rows = new Map();
function add(stage, key, outcome, samples){
    const id=key.join('|');
    if(!rows.has(id)) rows.set(id,{key});
    if(rows.get(id)[stage]) throw Error('Mixed or duplicate outcome: '+id);
    rows.get(id)[stage]=[outcome,...stats(samples)];
}
for(const [stage,num] of [['before',519],['after','integrated']]){
  for(const name of ['http','http-retest','http-post','mixed']){
    for(const line of file(name+'-'+stage+'.jsonl').split(/\r?\n/)){
      const r = JSON.parse(line);
      if(!r.workload) continue;
      const k=[name,r.size,r.accounts,r.phase,r.workload,'ms'];
      add(stage,k,r.outcome,r.samplesMs);
      const [,n,median,p95]=rows.get(k.join('|'))[stage];
      if(n!==r.n || Math.abs(median-r.median)>.01 || (n>=20 && p95!==r.p95)) throw Error('Incorrect statistic in '+k);
    }
  }
  for (const [key,a] of Object.entries(JSON.parse(file('saves-'+stage+'.json')))){
    const [workflow,condition,outcome]=key.split('/');
    add(stage,['service',1,1,condition,workflow,'ms'],outcome,a);
  }
  const retest = stage === 'before' ? 'baseline' : 'integration';
  for (const [key,a] of Object.entries(JSON.parse(file('retest-'+retest+'.json')))){
    const [workflow,condition,outcome]=key.split('/');
    add(stage,['retest',1,1,condition,workflow,'ms'],outcome,a);
  }
  for (const line of file('profile-'+stage+'.jsonl').split(/\r?\n/)){
    const {size,samples}=JSON.parse(line);
    for (const [name,metrics] of Object.entries(samples))
      for (const [unit,a] of Object.entries(metrics))
        add(stage,['profile',size,1,'isolated',name,unit],'success',a);
  }
  const loaded = JSON.parse(file('page-load-'+num+'.json'));
  if(loaded.rounds!==20 || loaded.failures || loaded.results.length!==loaded.rounds*12) throw Error('Inspect browser failures');
  const groups = Object.groupBy(loaded.results,r=>r.device+'/'+r.page+'/'+r.visit);
  for(const [key,visits] of Object.entries(groups)){
    const [device,page,visit]=key.split('/');
    for(const metric of ['requestMs','domReadyMs','usableMs','transferBytes','requests','sharedCssBytes','iconBytes','chartBytes'])
      add(stage,[device,1,1,visit,page,metric],'success',visits.map(v=>v[metric]));
  }
}
console.log('source,products,accounts,phase,workload,metric,before_outcome,before_n,before_median,before_p95,after_outcome,after_n,after_median,after_p95,median_change_percent');
for(const {key,before,after} of rows.values()){
    if(!before || !after) throw Error('Unmatched group '+key);
    console.log([...key,...before,...after,before[0]===after[0] && before[2]? +((after[2]/before[2]-1)*100).toFixed(1):''].join(','));
}
