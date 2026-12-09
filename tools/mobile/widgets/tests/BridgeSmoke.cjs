const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.resolve(__dirname, '../../../../public/js/tris-dev-widgets.js'), 'utf8');

async function scenario() {
    const listeners = {};
    const calls = [];
    let allowed = true;
    let release;
    let hits = 0;
    const payload = {schema_version:1,date:'2026-12-03',widget_status:{state:'incident',summary_problems:5},segments:[{text:'Synthetic greeting'}],focus:{tasks:[{title:'Synthetic task',done:false,id:123,editable:true,completion_url:'/focus/tasks/123/completion'}]},planner:{date:'2026-12-03',scope:'mine',events:[]}};
    const document = {hidden:false,readyState:'complete',querySelector:selector=>selector.includes('csrf-token')?{content:'synthetic-csrf-token-for-test-only'}:(allowed?{}:null),addEventListener:(key,fn)=>{listeners[key]=fn}};
    const location = {origin:'http://127.0.0.1:8765'};
    const window = {Capacitor:{getPlatform:()=> 'android',Plugins:{TrisWidgets:{
        publish:async args=>calls.push(['publish',JSON.parse(args.snapshot),args.csrf,args.startedAt]),
        clear:async()=>calls.push(['clear']),
        consumeDestination:async()=>({})
    }}},addEventListener:()=>{}};
    const fetch=async()=>{hits++; if(hits===2) await new Promise(resolve=>{release=resolve}); return {ok:true,json:async()=>payload}};
    vm.runInNewContext(source,{window,document,location,fetch,URL,URLSearchParams,Intl,Date,AbortController,
        setInterval:()=>0,setTimeout:()=>0,clearTimeout:()=>{}});
    const flush=()=>new Promise(resolve=>setImmediate(resolve));
    await flush();
    assert.equal(calls[0][0],'publish');
    assert.equal(calls[0][1].widget_status.summary_problems,5);
    assert.equal(calls[0][1].focus.tasks[0].title,'Synthetic task');
    assert.equal(calls[0][1].focus.tasks[0].id,123);
    assert.equal(calls[0][1].focus.tasks[0].editable,true);
    assert.equal(calls[0][1].focus.tasks[0].completion_url,'/focus/tasks/123/completion');
    assert.equal(calls[0][2],'synthetic-csrf-token-for-test-only');
    assert.match(calls[0][3],/^\d+$/);
    listeners.visibilitychange();
    await flush();
    assert.equal(hits,2);
    listeners.submit({target:{action:location.origin+'/logout'}});
    release();
    await flush();
    assert.deepEqual(calls.map(c=>c[0]),['publish','clear']);
    allowed=false;
    listeners['livewire:navigated']();
    await flush();
    assert.equal(calls.at(-1)[0],'clear');
}
scenario().then(()=>console.log('DEV widget bridge smoke passed')).catch(error=>{console.error(error);process.exitCode=1;});
