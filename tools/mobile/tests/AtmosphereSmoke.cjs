const fs=require('node:fs');
const vm=require('node:vm');
const path=require('node:path');
async function runAtmosphereSmoke(source,execute) {
    const assert=(ok,message)=>{if(!ok)throw Error(message);};
    let hidden=false,preview='',calls=0,registered,stored=null;
    let nextFrame=0,drawCalls=0,canvasAvailable=true;
    const frames=new Map();
    const requestAnimationFrame=fn=>{frames.set(++nextFrame,fn);return nextFrame;};
    const cancelAnimationFrame=id=>frames.delete(id);
    const context={createRadialGradient:()=>({addColorStop(){}}),createLinearGradient:()=>({addColorStop(){}}),fillRect(){drawCalls++;},drawImage(){},save(){},restore(){},translate(){},rotate(){},beginPath(){},ellipse(){},fill(){}};
    const handlers=new Map();
    const events={addEventListener:(name,fn)=>{const a=handlers.get(name)||new Set();a.add(fn);handlers.set(name,a);},
        removeEventListener:(name,fn)=>handlers.get(name)?.delete(fn),
        dispatchEvent:event=>{for(const fn of handlers.get(event.type)||[])fn(event);}};
    const doc={...events,get hidden(){return hidden;},createElement:()=>({dataset:{},style:{setProperty(){}},getContext:()=>canvasAvailable?context:null})};
    class Node {
        constructor(){this.dataset={active:'true',endpoint:'/menu/atmosphere'};this.isConnected=true;this.nodes={};}
        querySelector(key){return this.nodes[key]??=( {textContent:'',children:[],append(v){this.children.push(v);},getContext:()=>canvasAvailable?context:null} );}
        toggleAttribute(key,on){const k=key.slice(5);if(on)this.dataset[k]='';else delete this.dataset[k];}
        removeAttribute(key){delete this.dataset[key.slice(5).replace(/-([a-z])/g,(_,c)=>c.toUpperCase())];}
    }
    class Params{get(){return preview;}}
    class Abort{constructor(){this.signal={aborted:false};}abort(){this.signal.aborted=true;}}
    const window={...events};
    const payload={available:true,city:'Милан',scene:'rain',condition:'Дождь',temperature:9,night:false,observed_at:Math.floor(Date.now()/1000)};
    const env={requestAnimationFrame,cancelAnimationFrame,window,document:doc,navigator:{connection:{saveData:false}},location:{search:''},HTMLElement:Node,URLSearchParams:Params,AbortController:Abort,Event:class{constructor(type){this.type=type;}},customElements:{get:()=>null,define:(_,c)=>registered=c},localStorage:{getItem:()=>stored,setItem:(_,v)=>stored=v},setTimeout:()=>1,clearTimeout:()=>{},fetch:async()=>{calls++;return {ok:true,json:async()=>payload};}};
    execute(source,env);
    const flush=async()=>{for(let i=0;i<12;i++)await Promise.resolve();};
    const el=new registered();el.connectedCallback();await flush();
    assert(el.dataset.scene==='rain'&&el.temp.textContent==='9°','live current weather');
    assert(el.dataset['rain-depth']===undefined && el.dataset.rainDepth==='rain'&&frames.size===1&&drawCalls>0,'Rain Depth canvas and one frame loop');
    assert(el.city.textContent==='Милан'&&el.condition.textContent==='Дождь'&&el.icon.innerHTML.includes('<svg'),'readable weather and glyph');
    assert(calls===1&&el.particles.children.length===24,'bounded weather request and particles');
    assert(el.dataset.material==='wet'&&el.innerHTML.includes('tris-atmo-optics'),'rain uses wet optical material');
    assert(el.particles.children.filter(p=>p.dataset.depth==='near').length===6,'bounded foreground particle depth');
    el.dataset.active='false';el.attributeChangedCallback();
    assert(!('running' in el.dataset)&&frames.size===0,'pause while searching cancels canvas frame');
    el.dataset.active='true';el.attributeChangedCallback();
    assert(calls===1&&'running' in el.dataset&&frames.size===1,'resume without unnecessary fetch or duplicate frame');
    hidden=true;doc.dispatchEvent({type:'visibilitychange'});
    assert(!('running' in el.dataset)&&frames.size===0,'pause while hidden');
    hidden=false;doc.dispatchEvent({type:'visibilitychange'});
    window.TrisAtmosphere.setEnabled(false);
    assert(stored==='0'&&!('running' in el.dataset),'profile setting stops rendering');
    window.TrisAtmosphere.setEnabled(true);
    el.disconnectedCallback();
    assert(!('scene' in el.dataset)&&!el.request&&frames.size===0&&!el.rainDepth,'cleanup on SPA removal');
    preview='snow';const demo=new registered();demo.connectedCallback();await flush();
    assert(demo.dataset.scene==='snow'&&demo.condition.textContent.startsWith('Демо')&&demo.temp.textContent===''&&calls===1,'preview clearly labelled and no provider fetch');
    assert(demo.dataset.material==='frost','snow uses frost material');
    demo.disconnectedCallback();
    preview='storm';const storm=new registered();storm.connectedCallback();await flush();
    assert(storm.dataset.material==='pressure'&&calls===1,'storm has separate material without fetch');
    storm.disconnectedCallback();
    preview='sun';const sun=new registered();sun.connectedCallback();await flush();
    assert(sun.dataset.material==='diffusion','clear weather retains diffusion');
    sun.disconnectedCallback();
    preview='';payload.observed_at-=4*3600;const stale=new registered();stale.connectedCallback();await flush();
    assert(stale.dataset.scene==='neutral'&&stale.temp.textContent===''&&stale.condition.textContent==='Погода недоступна','stale weather gets explicit neutral fallback');
    stale.disconnectedCallback();
    const forced=new registered();forced.dataset.defaultPreview='rain';forced.connectedCallback();await flush();
    assert(forced.dataset.scene==='rain'&&forced.city.textContent==='Милан'&&forced.condition.textContent==='Демо · Дождь'&&forced.temp.textContent==='9°'&&calls===2,'default DEV rain is labelled and never fetches provider');
    forced.disconnectedCallback();
    preview='heavy-rain';const heavy=new registered();heavy.connectedCallback();await flush();
    assert(heavy.dataset.rainDepth==='heavy'&&frames.size===1&&calls===2,'explicit heavy rain preview');
    heavy.disconnectedCallback();
    preview='cloud';const cloud=new registered();cloud.connectedCallback();await flush();
    assert(cloud.dataset.rainDepth==='cloud','cloud preview');cloud.disconnectedCallback();
    canvasAvailable=false;preview='rain';const fallback=new registered();fallback.connectedCallback();await flush();
    assert(!fallback.dataset.rainDepth&&fallback.dataset.scene==='rain'&&frames.size===0,'canvas failure leaves CSS fallback');
    fallback.disconnectedCallback();canvasAvailable=true;
    preview='live';const live=new registered();live.dataset.defaultPreview='rain';live.connectedCallback();await flush();
    assert(live.dataset.scene==='neutral'&&calls===3,'live override still queries provider and rejects stale weather');
    live.disconnectedCallback();
    return 'PASS: Rain Depth canvas lifecycle, cloud/heavy preview, CSS fallback, live weather, search pause, hidden pause, preference, cleanup, stale weather';
}

runAtmosphereSmoke(fs.readFileSync(path.resolve(__dirname,'../../../public/js/tris-atmosphere.js'),'utf8'),(source,context)=>vm.runInNewContext(source,context)).then(console.log).catch(error=>{console.error(error);process.exitCode=1;});
