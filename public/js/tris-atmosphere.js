/* TRIS Atmosphere: local DEV menu only. Weather is an optional presentation layer. */
(() => {
    if (window.TrisAtmosphere) return;
    const KEY = 'tris-atmosphere-enabled-v1';
    const scenes = Object.freeze({sun:'Ясно',cloud:'Облачно',rain:'Дождь',fog:'Туман',snow:'Снег',storm:'Гроза',dawn:'Рассвет',sunset:'Закат',night:'Ночь',wind:'Ветер'});
    // Original, compact weather glyphs: never inject provider-controlled markup.
    const cloud = '<path d="M5 18h13a4 4 0 0 0 .4-8A6 6 0 0 0 7 9a4.5 4.5 0 0 0-2 9Z"/>';
    const sun = '<circle cx="12" cy="12" r="4"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3M5 5l2 2m10 10 2 2M5 19l2-2M17 7l2-2"/>';
    const glyphs = Object.freeze({
        sun,cloud,
        rain:'<path d="M5 14h13a4 4 0 0 0 .4-8A6 6 0 0 0 7 5a4.5 4.5 0 0 0-2 9Z"/><path d="m8 17-2 4m7-4-2 4m7-4-2 4"/>',
        snow:'<path d="M12 2v20M3.3 7l17.4 10M3.3 17 20.7 7M9 4l3 3 3-3M9 20l3-3 3 3M4 10l4-.8-1-4M20 14l-4 .8 1 4M4 14l4 .8-1 4M20 10l-4-.8 1-4"/>',
        storm:'<path d="M5 13h13a4 4 0 0 0 .4-8A6 6 0 0 0 7 4a4.5 4.5 0 0 0-2 9Z"/><path d="m13 13-4 5h4l-2 5 6-7h-5"/>',
        fog:'<path d="M3 9h18M5 13h14M3 17h18M7 5h10M7 21h10"/>',
        dawn:'<path d="M3 18h18M5 22h14M7 17a5 5 0 0 1 10 0M12 2v5m-6 2 2 2m10-2-2 2"/>',
        sunset:'<path d="M3 18h18M5 22h14M7 17a5 5 0 0 1 10 0M12 2v5m-3-3 3 3 3-3"/>',
        night:'<path d="M20 15.5A8.6 8.6 0 0 1 8.5 4 9 9 0 1 0 20 15.5Z"/>',
        wind:'<path d="M3 8h13a3 3 0 1 0-3-3M3 12h17a2.5 2.5 0 1 1-2.5 2.5M3 16h9a3 3 0 1 1-3 3"/>',
        neutral:'<circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-8h.01"/>'
    });
    const REFRESH_MS = 15 * 60 * 1000;
    let enabled = true;
    try { enabled = localStorage.getItem(KEY) !== '0'; } catch {}
    window.TrisAtmosphere = {
        get enabled() { return enabled; },
        setEnabled(value) {
            enabled = Boolean(value);
            try { localStorage.setItem(KEY, enabled ? '1' : '0'); } catch {}
            window.dispatchEvent(new Event('tris:atmosphere-preference'));
            return enabled;
        }
    };
    function validWeather(value) {
        const now = Math.floor(Date.now()/1000);
        return value?.available === true && Object.hasOwn(scenes, value.scene) &&
            ['Милан','Комо','Рим'].includes(value.city) && typeof value.condition === 'string' &&
            value.condition.length > 0 && value.condition.length <= 60 &&
            Number.isInteger(value.temperature) && value.temperature >= -90 && value.temperature <= 65 &&
            typeof value.night === 'boolean' && Number.isInteger(value.observed_at) &&
            value.observed_at >= now - 3*3600 && value.observed_at <= now + 300;
    }
    // Metamorphosis: precipitation deforms the same scalar color field as the sky.
    // Fixed resolution and a bounded frame rate; no overlay sprites or UI sampling.
    class Metamorphosis {
        constructor(canvas) {
            this.canvas=canvas; this.ctx=canvas.getContext('2d',{alpha:false});
            if(!this.ctx)throw Error('Atmosphere canvas unavailable');
            this.W=192;this.H=256;
            this.field=document.createElement('canvas');this.field.width=this.W;this.field.height=this.H;
            this.fc=this.field.getContext('2d');this.im=this.fc.createImageData(this.W,this.H);
            this.effects=new Float32Array(this.W*this.H);
            this.warp=new Float32Array(this.W*this.H);
            const raw={rain:['071449','103aaf','1475df','21c7ec','b4f4ff'],
                snow:['344c9c','7290db','a7bced','dbeaff','fffaff'],
                storm:['0b1039','25236c','4833aa','8364d6','e0a7f3'],
                wind:['13396e','205caa','428abd','7ed3df','c8f1f0'],
                sun:['d76e21','ff982b','ffc43a','ffe596','fff4d8'],
                cloud:['344c75','597ca8','91b0cd','b8d2e8','e2e8ef'],
                fog:['63708e','899ab0','b3c2d0','d0dbe4','efedf0'],
                dawn:['615d9e','a087c5','efabb7','ffc292','ffe4b9'],
                sunset:['49265e','96366e','de5651','ff943a','ffda72'],
                night:['070c28','101b48','23356f','44518f','8088ba']};
            this.palettes=Object.fromEntries(Object.entries(raw).map(([k,v])=>[k,v.map(c=>[0,2,4].map(i=>parseInt(c.slice(i,i+2),16)))]));
            let seed=414;const rnd=()=>{seed=(Math.imul(seed,1664525)+1013904223)>>>0;return seed/4294967296};
            this.drops=Array.from({length:160},()=>({x:rnd(),y:rnd(),r:rnd(),p:rnd()*6.283,s:rnd()}));
            this.texture=document.createElement('canvas');this.texture.width=192;this.texture.height=192;
            const nc=this.texture.getContext('2d'),ni=nc.createImageData(192,192);
            for(let i=0;i<ni.data.length;i+=4){const c=rnd()>.5?255:0;ni.data[i]=ni.data[i+1]=ni.data[i+2]=c;ni.data[i+3]=rnd()*70;}
            nc.putImageData(ni,0,0);
            for(let i=160;i<760;i++)this.drops.push({x:rnd(),y:rnd(),r:rnd(),p:rnd()*6.283,s:rnd()});
            this.time=0;this.last=null;this.frameId=null;
            this.tick=ms=>{
                this.frameId=null;
                if(!this.running)return;
                if(this.last===null)this.last=ms;
                if(ms-this.last>=41){
                    this.time+=Math.min(.10,(ms-this.last)/1000)*(100/65);
                    this.last=ms;this.draw();
                }
                if(this.running)this.frameId=requestAnimationFrame(this.tick);
            };
        }
        draw() {
            const W=this.W,H=this.H,scene=this.scene,t=this.time,f=this.intensity/100;
            const wet=scene==='rain'||scene==='storm',snow=scene==='snow';
            const a=t*(scene==='wind'?.58:scene==='storm'?.32:.14)*(.5+f);
            const clamp=v=>Math.max(0,Math.min(1,v));
            const smooth=v=>{v=clamp(v);return v*v*(3-2*v)};
            const effects=this.effects,warp=this.warp;effects.fill(0);warp.fill(0);
            const liquid=scene==='rain'||snow;
            if(liquid){
                // Approved Liquid & Frost preset: density x5, size 0, contrast 100.
                const count=Math.round(f*(snow?750:590));
                for(let i=0;i<count;i++){
                    const p=this.drops[i],r=(.65+p.r*1.25)*.55*(snow?1.25:1);
                    const velocity=snow?.008+p.s*.022:.055+p.s*.085;
                    const yy=((p.y+t*velocity*(.65+f*.35))%1.12-.06)*H;
                    const xx=((p.x+(snow?.034:.006)*Math.sin(t*.6+p.p)+10)%1)*W;
                    const pulse=1+.22*Math.sin(t*.8+p.p);
                    const rx=r*pulse,ry=r*(snow?1.25:2.9+p.s*2.7)/pulse;
                    for(let y=Math.max(0,Math.floor(yy-ry*3.1));y<Math.min(H,yy+ry*2);y++){
                        const dy=(y-yy)/ry;
                        const center=xx+Math.sin(dy*.95+p.p+t*.45)*rx*(snow?.4:.18);
                        for(let x=Math.max(0,Math.floor(center-rx*2.2));x<Math.min(W,center+rx*2.2);x++){
                            const dx=(x-center)/rx,k=y*W+x,dist=dx*dx+dy*dy;
                            if(snow){
                                const bloom=Math.exp(-dist*1.25);
                                const shadow=Math.exp(-((dx+.2)**2+(dy+.2)**2)*.85);
                                const glint=Math.exp(-((dx-.25)**2+(dy-.3)**2)*3.1);
                                effects[k]+=bloom*.20-shadow*.11+glint*.25;
                                warp[k]+=bloom*.08;
                            }else{
                                const body=Math.exp(-dist*1.45);
                                const edge=Math.exp(-((Math.sqrt(dist)-.8)**2)*10)*Math.exp(-dist*.40);
                                const shade=Math.exp(-((dx+.3)**2+(dy+.28)**2)*1.6);
                                const tail=dy<0?Math.exp(-dx*dx*4+dy*1.6):0;
                                effects[k]+=edge*.24-body*.24-shade*.12+tail*.06;
                                warp[k]+=body*.18;
                            }
                        }
                    }
                }
            }else if(wet){
                const count=Math.round(f*(snow?76:64));
                for(let i=0;i<count;i++){
                    const p=this.drops[i],r=(3+p.r*6.5)*.4*(snow?1.12:1);
                    const yy=((p.y+t*(snow?.012+p.s*.018:.028+p.s*.045)*(.65+.35*f))%1.35-.17)*H;
                    const xx=(p.x+.035*Math.sin(t*.43+p.p)+.013*Math.sin(yy*.04+p.p))*W;
                    const pulse=1+.22*Math.sin(t*1.1+p.p);
                    const rx=r*pulse,ry=r*(snow?1.1:1.75+p.s*.9)/pulse;
                    const tail=snow?0:ry*(2.5+p.s*3),spread=2;
                    for(let y=Math.max(0,Math.floor(yy-tail-ry*spread));y<Math.min(H,yy+ry*spread);y++){
                        const dy=(y-yy)/ry;
                        const center=xx+(wet?Math.sin(dy*.7+p.p+t*.23)*rx*.24:0);
                        for(let x=Math.max(0,Math.floor(center-rx*spread));x<Math.min(W,center+rx*spread);x++){
                            const dx=(x-center)/rx,k=y*W+x;
                            const body=Math.exp(-(dx*dx+dy*dy)*1.25);
                            if(wet){
                                const trail=dy<0?Math.exp(-dx*dx*(2.4+Math.abs(dy)*.8))*Math.exp(dy/(2.2+p.s*2)):0;
                                const rim=Math.exp(-((dx-.14)**2+(dy-.68)**2)*3.2);
                                const shade=Math.exp(-((dx+.16)**2+(dy+.25)**2)*1.8);
                                effects[k]+=body*.24+trail*.20+rim*.57-shade*.43;
                            }else{
                                const cross=Math.exp(-Math.abs(dx)*3.2-dy*dy*.64)+Math.exp(-Math.abs(dy)*3.2-dx*dx*.64);
                                effects[k]+=(body*.42+cross*.13)*(.8+.2*Math.sin(t*.7+p.p));
                            }
                        }
                    }
                }
            }
            const pal=this.palettes[scene]||this.palettes.rain,data=this.im.data;
            const dark=this.night&&scene!=='night'&&scene!=='dawn'&&scene!=='sunset'?.77:1;
            for(let iy=0;iy<H;iy++)for(let ix=0;ix<W;ix++){
                const k=iy*W+ix,x=ix/(W-1),y=iy/(H-1),m=liquid?warp[k]:effects[k]*.8;
                const u=x*2.7+y*(scene==='wind'?3.8:wet?1.4:1.9)+.55*Math.sin(y*5.2-a*.7)+m;
                const v=y*2.3-x*1.1+.45*Math.sin(x*5+a)-(liquid?m*.35:effects[k]*.35);
                let z=.47+.22*Math.sin(u*2.2+Math.sin(v*2.4-a)*1.5+a)+.143*Math.cos(v*3.1-u*.9+a*.65)+.09*Math.sin(x*7-y*4+a);
                if(scene==='fog')z=.25+z*.55;
                if(snow)z=.12+z*.83;
                if(wet||snow)z+=effects[k];
                if(scene==='storm')z+=Math.pow(Math.max(0,Math.sin(t*.55-1)),12)*.17*f*Math.exp(-((x-.73)**2+(y-.28)**2)*7);
                const q=clamp(z)*4,j=Math.min(3,Math.floor(q)),b=smooth(q-j),o=k*4;
                for(let c=0;c<3;c++)data[o+c]=(pal[j][c]*(1-b)+pal[j+1][c]*b)*dark;
                data[o+3]=255;
            }
            this.fc.putImageData(this.im,0,0);
            const w=Math.min(720,Math.max(1,this.canvas.clientWidth)),h=Math.min(1100,Math.max(1,this.canvas.clientHeight));
            if(this.canvas.width!==w||this.canvas.height!==h){this.canvas.width=w;this.canvas.height=h}
            const ctx=this.ctx;ctx.imageSmoothingEnabled=true;ctx.imageSmoothingQuality='high';
            ctx.drawImage(this.field,0,0,w,h);
            ctx.save();ctx.globalAlpha=.21;ctx.fillStyle=ctx.createPattern(this.texture,'repeat');ctx.fillRect(0,0,w,h);ctx.restore();
            const vg=ctx.createRadialGradient(w*.5,h*.45,h*.1,w*.5,h*.45,h*.8);
            vg.addColorStop(0,'#00000000');vg.addColorStop(1,'#05132b2c');ctx.fillStyle=vg;ctx.fillRect(0,0,w,h);
        }
        show(scene,night,intensity,animate) {
            this.scene=scene;this.night=night;this.intensity=intensity;this.draw();
            if(!animate){this.stop();return}
            if(this.running)return;
            this.running=true;this.last=null;this.frameId=requestAnimationFrame(this.tick);
        }
        stop() {
            this.running=false;
            if(this.frameId!==null)cancelAnimationFrame(this.frameId);
            this.frameId=null;this.last=null;
        }
    }

    class MenuAtmosphere extends HTMLElement {
        static get observedAttributes() { return ['data-active']; }
        connectedCallback() {
            if (this.started) return;
            this.started = true;
            this.innerHTML = '<div class="tris-atmo-art" aria-hidden="true"><div class="tris-atmo-sky"></div><div class="tris-atmo-depth"></div><div class="tris-atmo-light"></div><div class="tris-atmo-optics"></div><div class="tris-atmo-particles"></div><div class="tris-atmo-fade"></div><canvas class="tris-atmo-rain-depth" aria-hidden="true"></canvas></div><div class="tris-atmo-readout"><span class="tris-atmo-icon" aria-hidden="true"></span><span class="tris-atmo-heading"><span class="tris-atmo-city"></span><span class="tris-atmo-condition"></span></span><span class="tris-atmo-temp"></span></div>';
            this.icon = this.querySelector('.tris-atmo-icon');
            this.temp = this.querySelector('.tris-atmo-temp');
            this.condition = this.querySelector('.tris-atmo-condition');
            this.city = this.querySelector('.tris-atmo-city');
            this.particles = this.querySelector('.tris-atmo-particles');
            this.rainCanvas = this.querySelector('.tris-atmo-rain-depth');
            this.rainDepth = null;
            this.reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)');
            for (let i=0; i<24; i++) {
                const particle = document.createElement('i');
                // Deterministic, irregular depth distribution; no per-frame JS.
                const near = i % 4 === 0;
                const far = i % 4 === 1;
                particle.dataset.depth = near ? 'near' : far ? 'far' : 'mid';
                particle.style.setProperty('--x', ((i*37+11)%100)+'%');
                particle.style.setProperty('--y', ((i*29+7)%71)+'%');
                particle.style.setProperty('--delay', (-i*.71)+'s');
                particle.style.setProperty('--duration', (3.6+(i%7)*.58)+'s');
                particle.style.setProperty('--length', (near ? 42+(i%5)*12 : far ? 12+(i%5)*5 : 23+(i%6)*7)+'px');
                particle.style.setProperty('--size', (near ? 6+(i%3)*2 : far ? 1.5+(i%3)*.5 : 3+(i%3))+'px');
                particle.style.setProperty('--alpha', String(near ? .67 : far ? .30 : .48));
                this.particles.append(particle);
            }
            this.onState = () => this.update();
            document.addEventListener('visibilitychange',this.onState);
            window.addEventListener('tris:atmosphere-preference',this.onState);
            window.addEventListener('pageshow',this.onState);
            window.addEventListener('online',this.onState);
            navigator.connection?.addEventListener?.('change',this.onState);
            this.reducedMotion?.addEventListener?.('change',this.onState);
            // Optional explicit DEV art-direction preview, never presented as live weather.
            const preview = new URLSearchParams(location.search).get('atmosphere');
            const defaultPreview = this.dataset.defaultPreview;
            const requested = preview ?? defaultPreview;
            const variant = {'light-rain':['rain',25],'heavy-rain':['rain',100],'light-snow':['snow',25],'heavy-snow':['snow',100]}[requested];
            this.preview = requested === 'live' ? null : variant?.[0] ?? (Object.hasOwn(scenes,requested) ? requested : null);
            this.previewIntensity = variant?.[1] ?? (['rain','snow'].includes(this.preview)?60:100);
            this.update();
        }
        disconnectedCallback() {
            this.stop();
            if (!this.started) return;
            document.removeEventListener('visibilitychange',this.onState);
            window.removeEventListener('tris:atmosphere-preference',this.onState);
            window.removeEventListener('pageshow',this.onState);
            window.removeEventListener('online',this.onState);
            navigator.connection?.removeEventListener?.('change',this.onState);
            this.reducedMotion?.removeEventListener?.('change',this.onState);
            this.rainDepth = null;
            this.removeAttribute('data-rain-depth');
            this.started = false;
            this.weather = null;
            this.fetchedAt = 0;
            this.removeAttribute('data-scene');
            this.removeAttribute('data-material');
        }
        attributeChangedCallback() { if (this.started) this.update(); }
        active() {
            return this.isConnected && this.dataset.active === 'true' && enabled && !document.hidden;
        }
        stop() {
            clearTimeout(this.timer);
            this.timer = null;
            this.request?.abort();
            this.request = null;
            this.removeAttribute('data-running');
            this.rainDepth?.stop();
        }
        update() {
            if (!this.active()) {
                this.stop();
                return;
            }
            this.dataset.running = 'true';
            this.toggleAttribute('data-static', navigator.connection?.saveData === true);
            clearTimeout(this.timer);
            if (this.preview) {
                this.paint({scene:this.preview,night:this.preview==='night',condition:'Демо · '+scenes[this.preview],intensity:this.previewIntensity,city:this.preview==='rain'?'Милан':null,temperature:this.preview==='rain'?9:null,preview:true});
                return;
            }
            if (this.weather && !validWeather(this.weather)) {
                this.weather = null;
            }
            if (!this.weather) this.paintFallback(this.fetchedAt ? 'Погода недоступна' : 'Загружаем погоду…');
            else this.paint(this.weather);
            if (this.request) return;
            const elapsed = Date.now() - (this.fetchedAt || 0);
            if (elapsed < REFRESH_MS) {
                this.timer = setTimeout(()=>this.update(),REFRESH_MS-elapsed);
                return;
            }
            void this.load();
        }
        paintFallback(condition = 'Погода недоступна') {
            // A neutral material and an explicit label, never invented weather.
            this.paint({scene:'neutral',night:false,condition,temperature:null});
        }
        paint(value) {
            this.dataset.scene = value.scene;
            const glyph = Object.hasOwn(glyphs,value.scene) ? glyphs[value.scene] : glyphs.neutral;
            this.icon.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" focusable="false">'+glyph+'</svg>';
            // Each condition has its own material/motion, not a generic particle overlay.
            this.dataset.material = ({rain:'wet',snow:'frost',storm:'pressure'})[value.scene] || 'diffusion';
            this.toggleAttribute('data-night', value.night === true);
            this.temp.textContent = value.temperature === null ? '' : value.temperature+'°';
            this.city.textContent = value.city || '';
            this.condition.textContent = value.condition;
            this.paintRainDepth(value);
        }
        paintRainDepth(value) {
            if (!Object.hasOwn(scenes,value.scene) || !this.active()) {
                this.rainDepth?.stop();
                this.removeAttribute('data-rain-depth');
                return;
            }
            const intensity = Number.isInteger(value.intensity) && value.intensity>=0 && value.intensity<=100
                ? value.intensity : ['rain','snow','storm'].includes(value.scene)?60:100;
            try {
                this.rainDepth ??= new Metamorphosis(this.rainCanvas);
                this.dataset.rainDepth = 'metamorphosis';
                this.rainDepth.show(value.scene,value.night===true,intensity,!(this.reducedMotion?.matches||navigator.connection?.saveData));
            } catch {
                this.rainDepth?.stop();this.rainDepth=null;
                this.removeAttribute('data-rain-depth');
            }
        }
        async load() {
            const endpoint = this.dataset.endpoint;
            if (endpoint !== '/menu/atmosphere') return;
            const controller = new AbortController();
            this.request = controller;
            const timeout = setTimeout(()=>controller.abort(),17000);
            try {
                const response = await fetch(endpoint,{credentials:'same-origin',cache:'no-store',redirect:'error',
                    headers:{Accept:'application/json'},signal:controller.signal});
                const value = response.ok ? await response.json() : null;
                if (controller.signal.aborted || this.request !== controller || !this.active()) return;
                this.weather = validWeather(value) ? value : null;
                if (this.weather) this.paint(this.weather);
                else this.paintFallback();
            } catch {
                if (this.request === controller && this.active()) {
                    if (!this.weather || !validWeather(this.weather)) {
                        this.weather = null;
                        this.paintFallback();
                    }
                }
            } finally {
                clearTimeout(timeout);
                if (this.request === controller) {
                    this.request = null;
                    this.fetchedAt = Date.now();
                    if (this.active()) this.timer = setTimeout(()=>this.update(),REFRESH_MS);
                }
            }
        }
    }
    if (!customElements.get('tris-menu-atmosphere')) customElements.define('tris-menu-atmosphere',MenuAtmosphere);
})();
