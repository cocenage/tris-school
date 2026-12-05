const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
async function runWidgetNavigationSmoke(source, execute) {
    const assert = (ok,msg) => { if (!ok) throw new Error(msg); };
    const listeners = new Map(), docListeners = new Map(), classes = new Set(), calls = [];
    let approved = true, mounted = true, reduced = false, pending = {path:'/home?widget=planner'}, nativeListener;
    const listen = (map,k,fn) => { const arr = map.get(k) || []; arr.push(fn); map.set(k,arr); };
    class CustomEvent {
        constructor(type,options={}) { this.type=type; this.detail=options.detail; this.defaultPrevented=false; }
        preventDefault() { this.defaultPrevented=true; }
    }
    const window = {
        Capacitor:{getPlatform:()=> 'android',Plugins:{TrisWidgets:{
            consumeDestination:async()=>{const item=pending;pending=null;return item||{};},
            clear:async()=>{},publish:async()=>{},addListener:(_,fn)=>{nativeListener=fn;}
        }}},
        Livewire:{navigate:path=>calls.push(['spa',path])},
        matchMedia:()=>({matches:reduced}),
        addEventListener:(k,fn)=>listen(listeners,k,fn),
        dispatchEvent:event=>{
            if(event.type==='tris:widget-open-home' && mounted) {calls.push(['mode',event.detail.mode]);event.preventDefault();}
            for(const fn of listeners.get(event.type)||[])fn(event);
            return !event.defaultPrevented;
        }
    };
    const document = {
        hidden:false, readyState:'complete',
        documentElement:{classList:{add:k=>classes.add(k),remove:k=>classes.delete(k)}},
        querySelector:s=>s==='[data-tris-widget-session]'?(approved?{}:null):s==='.tris-app-shell > main'?{animate:()=>calls.push(['animate'])}:null,
        addEventListener:(k,fn)=>listen(docListeners,k,fn)
    };
    const location={origin:'http://127.0.0.1:8765',pathname:'/home',search:'',
        reload:()=>calls.push(['reload']),assign:path=>calls.push(['assign',path])};
    const context={window,document,location,CustomEvent,URL,URLSearchParams,Intl,Date,AbortController,
        fetch:()=>new Promise(()=>{}),setInterval:()=>0,setTimeout:()=>0,clearTimeout:()=>{}};
    execute(source,context);
    const flush=async()=>{for(let i=0;i<16;i++)await Promise.resolve();};
    const tap=async path=>{pending={path};nativeListener();await flush();};
    const emit=async k=>{for(const fn of docListeners.get(k)||[])fn();await flush();};
    await flush();
    assert(JSON.stringify(calls)==='[["mode","planner"]]','warm planner must reuse home without a second animation');
    await tap('/home');
    assert(calls.some(c=>c[0]==='mode'&&c[1]==='focus'),'second tap must open focus');
    assert(!calls.some(c=>c[0]==='reload'||c[0]==='assign'),'home must not reload');
    await tap('/tasks/123');
    assert(classes.has('tris-widget-navigation'),'hide progress only during widget navigation');
    assert(calls.some(c=>c[0]==='spa'&&c[1]==='/tasks/123'),'task uses SPA');
    location.pathname='/tasks/123';
    await emit('livewire:navigated');
    assert(!classes.has('tris-widget-navigation'),'clear widget-only progress style after arrival');
    const before=calls.length;
    reduced=true;
    await tap('/tasks/123');
    assert(calls.length===before,'same route with reduced motion must not animate/reload');
    reduced=false;
    location.pathname='/home';mounted=false;
    await tap('/home?widget=planner');
    const prior=calls.length;
    mounted=true;
    window.dispatchEvent(new CustomEvent('tris:widget-home-ready'));
    assert(calls.length===prior+1&&calls[prior][1]==='planner','late mount receives requested mode');
    document.hidden=true;
    await tap('/home');
    assert(calls.at(-1)[0]==='mode'&&calls.at(-1)[1]==='focus','native intent applies before foreground visibility');
    document.hidden=false;
    assert(!calls.some(c=>c[0]==='animate'),'launcher is the only arrival animation');
    const previous=calls.length;
    approved=false;
    await tap('/shift-plan');
    assert(calls.length===previous,'unapproved session must not navigate');
    return 'PASS: repeated widget taps, warm home, SPA task, reduced motion, late mount, hidden native intent, no double animation, role gate';
}

runWidgetNavigationSmoke(fs.readFileSync(path.resolve(__dirname,'../../../../public/js/tris-dev-widgets.js'),'utf8'), (source,context)=>vm.runInNewContext(source,context)).then(console.log).catch(error=>{console.error(error);process.exitCode=1;});
