/* TRIS Atmosphere: local DEV menu only. Weather is an optional presentation layer. */
(() => {
    if (window.TrisAtmosphere) return;
    const KEY = 'tris-atmosphere-enabled-v1';
    const scenes = Object.freeze({sun:'Ясно',cloud:'Облачно',rain:'Дождь',fog:'Туман',snow:'Снег',storm:'Гроза',dawn:'Рассвет',sunset:'Закат',night:'Ночь'});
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
    class MenuAtmosphere extends HTMLElement {
        static get observedAttributes() { return ['data-active']; }
        connectedCallback() {
            if (this.started) return;
            this.started = true;
            this.innerHTML = '<div class="tris-atmo-art" aria-hidden="true"><div class="tris-atmo-sky"></div><div class="tris-atmo-depth"></div><div class="tris-atmo-light"></div><div class="tris-atmo-optics"></div><div class="tris-atmo-particles"></div><div class="tris-atmo-fade"></div></div><div class="tris-atmo-readout"><span class="tris-atmo-temp"></span><span class="tris-atmo-condition"></span></div>';
            this.temp = this.querySelector('.tris-atmo-temp');
            this.condition = this.querySelector('.tris-atmo-condition');
            this.particles = this.querySelector('.tris-atmo-particles');
            for (let i=0; i<46; i++) {
                const particle = document.createElement('i');
                // Deterministic, irregular depth distribution; no per-frame JS.
                const near = i % 4 === 0;
                const far = i % 4 === 1;
                particle.dataset.depth = near ? 'near' : far ? 'far' : 'mid';
                particle.style.setProperty('--x', ((i*37+11)%103)+'%');
                particle.style.setProperty('--y', ((i*29+7)%71)+'%');
                particle.style.setProperty('--delay', (-i*.71)+'s');
                particle.style.setProperty('--duration', (1.7+(i%7)*.38)+'s');
                particle.style.setProperty('--length', (near ? 36+(i%5)*9 : far ? 13+(i%5)*4 : 22+(i%6)*6)+'px');
                particle.style.setProperty('--size', (near ? 6+(i%3)*2 : far ? 1.5+(i%3)*.5 : 3+(i%3))+'px');
                particle.style.setProperty('--alpha', String(near ? .49 : far ? .15 : .31));
                this.particles.append(particle);
            }
            this.onState = () => this.update();
            document.addEventListener('visibilitychange',this.onState);
            window.addEventListener('tris:atmosphere-preference',this.onState);
            window.addEventListener('pageshow',this.onState);
            window.addEventListener('online',this.onState);
            navigator.connection?.addEventListener?.('change',this.onState);
            // Optional explicit DEV art-direction preview, never presented as live weather.
            const preview = new URLSearchParams(location.search).get('atmosphere');
            this.preview = Object.hasOwn(scenes,preview) ? preview : null;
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
                this.paint({scene:this.preview,night:this.preview==='night',condition:'Демо · '+scenes[this.preview],temperature:null});
                return;
            }
            if (this.weather && !validWeather(this.weather)) {
                this.weather = null;
                this.removeAttribute('data-scene');
            }
            if (this.request) return;
            const elapsed = Date.now() - (this.fetchedAt || 0);
            if (elapsed < REFRESH_MS) {
                this.timer = setTimeout(()=>this.update(),REFRESH_MS-elapsed);
                return;
            }
            void this.load();
        }
        paint(value) {
            this.dataset.scene = value.scene;
            const variant = value.night && ['rain','storm','snow','fog','cloud'].includes(value.scene) ? '-night' : '';
            const art = value.scene === 'rain' && !variant ? 'rain-approved.jpg' : value.scene + variant + '.png';
            this.style.setProperty('--atmo-sky-image', 'url("/images/atmosphere-v2/' + art + '")');
            // Each condition has its own material/motion, not a generic particle overlay.
            this.dataset.material = ({rain:'wet',snow:'frost',storm:'pressure'})[value.scene] || 'diffusion';
            this.toggleAttribute('data-night', value.night === true);
            this.temp.textContent = value.temperature === null ? '' : value.temperature+'°';
            this.condition.textContent = value.city ? value.city+' · '+value.condition : value.condition;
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
                else this.removeAttribute('data-scene');
            } catch {
                if (this.request === controller && this.active()) {
                    this.weather = null;
                    this.removeAttribute('data-scene');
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
