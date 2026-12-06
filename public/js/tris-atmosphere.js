/* TRIS Atmosphere: local DEV menu only. Weather is an optional presentation layer. */
(() => {
    if (window.TrisAtmosphere) return;
    const KEY = 'tris-atmosphere-enabled-v1';
    const scenes = Object.freeze({sun:'Ясно',cloud:'Облачно',rain:'Дождь',fog:'Туман',snow:'Снег',storm:'Гроза',dawn:'Рассвет',sunset:'Закат',night:'Ночь'});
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
    // Rain Depth: fixed-resolution composition, cached sprites and cloud layers.
    // Nothing samples or modifies the UI. Canvas never receives pointer events.
    class RainDepth {
        constructor(canvas) {
            this.canvas = canvas;
            this.ctx = canvas.getContext('2d', {alpha:false});
            if (!this.ctx) throw Error('Rain Depth canvas unavailable');
            this.W = 312; this.H = 552;
            canvas.width = this.W; canvas.height = this.H;
            this.time = 0; this.frameId = null; this.last = null; this.seed = 8234;
            const rnd = () => {
                this.seed = (1664525*this.seed+1013904223)>>>0;
                return this.seed/4294967296;
            };
            const surface = (w,h) => {
                const c=document.createElement('canvas'); c.width=w; c.height=h;
                return c;
            };
            this.layers=Array.from({length:5},()=>{
                const s=surface(240,400),c=s.getContext('2d');
                for(let j=0;j<90;j++){
                    const x=rnd()*240,y=rnd()*400,r=12+rnd()*65;
                    const g=c.createRadialGradient(x,y,0,x,y,r);
                    g.addColorStop(0,'rgba(232,244,249,'+(rnd()*.18)+')');
                    g.addColorStop(.4,'rgba(200,218,230,.055)');g.addColorStop(1,'rgba(200,218,230,0)');
                    c.fillStyle=g;c.fillRect(x-r,y-r,r*2,r*2);
                }
                return s;
            });
            this.drops=Array.from({length:440},()=>({x:rnd()*this.W,y:rnd()*this.H,z:rnd(),s:rnd(),a:rnd(),phase:rnd()*6.28}));
            this.sprites=Array.from({length:8},(_,i)=>{
                const s=surface(28,100),c=s.getContext('2d');
                const g=c.createLinearGradient(0,0,0,100);
                g.addColorStop(0,'rgba(210,230,246,0)');g.addColorStop(.45,'rgba(210,230,246,.13)');
                g.addColorStop(.82,'rgba(224,239,250,.7)');g.addColorStop(1,'rgba(238,247,255,0)');
                c.fillStyle=g;c.filter='blur('+(.5+i*.35)+'px)';
                c.beginPath();c.ellipse(14,50,1+i*.36,47,0,0,6.283);c.fill();
                return s;
            });
            this.tick=(ms)=>{
                this.frameId=null;
                if(!this.running)return;
                if(this.last===null)this.last=ms;
                if(ms-this.last>=33){
                    this.time+=Math.min(.06,(ms-this.last)/1000);this.last=ms;
                    this.draw();
                }
                if(this.running)this.frameId=requestAnimationFrame(this.tick);
            };
        }
        draw() {
            const c=this.ctx,W=this.W,H=this.H,t=this.time,heavy=this.mode==='heavy',night=this.night;
            const g=c.createLinearGradient(W*.2,0,W*.8,H);
            g.addColorStop(0,night?'#192b40':heavy?'#20394f':'#466780');
            g.addColorStop(.48,night?'#344d65':heavy?'#3f5b73':'#7193a9');
            g.addColorStop(1,night?'#172d44':'#294c67');
            c.globalAlpha=1;c.fillStyle=g;c.fillRect(0,0,W,H);
            c.globalAlpha=night?.34:.72;
            this.layers.forEach((s,i)=>{
                const x=Math.sin(t*.035+i*1.9)*42-45,y=Math.cos(t*.023+i*1.4)*42-60;
                c.drawImage(s,x,y,W+90,H+110);
            });
            c.globalAlpha=1;
            const count=this.mode==='cloud'?0:heavy?440:260;
            for(let i=0;i<count;i++){
                const d=this.drops[i],z=d.z,v=(130+z*390)*(heavy?1.32:1),wind=.18+.035*Math.sin(t*.32);
                const y=(d.y+t*v)%(H+140)-85,x=((d.x-t*v*wind+Math.sin(d.phase+t*.3)*5)%(W+110)+W+110)%(W+110)-55;
                const len=13+z*z*65+d.s*13;
                c.save();c.translate(x,y);c.rotate(-wind);
                c.globalAlpha=(.12+z*.48)*(heavy?.95:.64);
                c.drawImage(this.sprites[Math.min(7,Math.floor(z*8))],-9,-len,18,len);c.restore();
            }
            const fog=c.createRadialGradient(W*.85,H*.55,0,W*.8,H*.55,W*.9);
            fog.addColorStop(0,'rgba(180,204,220,.19)');fog.addColorStop(1,'rgba(180,204,220,0)');
            c.fillStyle=fog;c.fillRect(0,0,W,H);
        }
        show(mode,night,animate) {
            this.mode=mode;this.night=night;
            this.draw();
            if(!animate){this.stop();return;}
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
            this.heavyPreview = preview === 'heavy-rain';
            this.preview = preview === 'live' ? null : this.heavyPreview ? 'rain' : Object.hasOwn(scenes,preview) ? preview : Object.hasOwn(scenes,defaultPreview) ? defaultPreview : null;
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
                this.paint({scene:this.preview,night:this.preview==='night',condition:'Демо · '+scenes[this.preview],city:this.preview==='rain'?'Милан':null,temperature:this.preview==='rain'?9:null,preview:true});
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
            if (!['rain','cloud'].includes(value.scene) || !this.active()) {
                this.rainDepth?.stop();
                this.removeAttribute('data-rain-depth');
                return;
            }
            // Live heavy-rain classification uses the existing provider label;
            // preview mode is explicit and never changes the weather payload.
            const mode = value.scene==='cloud'?'cloud':this.heavyPreview||/ливень|сильн.*дожд|heavy rain|torrential/i.test(value.condition)?'heavy':'rain';
            try {
                this.rainDepth ??= new RainDepth(this.rainCanvas);
                this.rainDepth.show(mode,value.night===true,!(this.reducedMotion?.matches||navigator.connection?.saveData));
                this.dataset.rainDepth = mode;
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
