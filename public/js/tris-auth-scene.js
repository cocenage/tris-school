(() => {
    const scene = document.querySelector('[data-auth-scene]');
    if (!scene) return;
    const content = scene.querySelector('[data-auth-content]');
    const notice = scene.querySelector('[data-auth-notice]');
    const home = new URL(scene.dataset.home, location.origin);
    const routes = new Set(['/login', '/access/connect', '/access/registration', '/access/pending', '/access/rejected']);
    const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
    let busy = false, leaving = false, poll = null;
    const wait = ms => new Promise(resolve => setTimeout(resolve, reduce ? 0 : ms));
    const local = value => { const url = new URL(value, location.href); if (url.origin !== location.origin) throw new Error('Unexpected destination'); return url; };
    const tell = message => { notice.textContent = message || ''; notice.hidden = !message; };
    const updateButton = (button, message) => {
        if (!button) return;
        button.disabled = true;
        const spinner = document.createElement('span'); spinner.className = 'tris-auth-spinner'; spinner.setAttribute('aria-hidden','true');
        button.replaceChildren(spinner, document.createTextNode(message));
    };
    async function finish(url) {
        leaving = true; clearTimeout(poll);
        if (!reduce) {
            const button = content.querySelector('.tris-auth-primary');
            if (button) { button.disabled = true; button.textContent = '✓  Доступ открыт'; }
            scene.classList.add('finish');
            const splash = scene.querySelector('.tris-auth-splash');
            await new Promise(resolve => {
                let timer;
                const done = () => { clearTimeout(timer); splash?.removeEventListener('animationend', done); resolve(); };
                splash?.addEventListener('animationend', done, {once:true});
                timer = setTimeout(done, 2500);
            });
            // Home remains independently authorized by the server. Carry only a short visual handoff.
            try { sessionStorage.setItem('tris-auth-handoff', String(Date.now())); } catch (_) {}
        }
        location.replace(url.href);
    }
    async function load(url, options = {}, mode = 'push') {
        url = local(url);
        const response = await fetch(url.href, { credentials:'same-origin', cache:'no-store', ...options, headers:{Accept:'text/html', ...(options.headers || {})} });
        const destination = local(response.url || url.href);
        if (!response.ok) throw new Error('HTTP '+response.status);
        // An approved home response is issued only after the existing server-side access middleware.
        if (destination.pathname === home.pathname) return finish(destination);
        if (!routes.has(destination.pathname)) { leaving = true; location.replace(destination.href); return; }
        const doc = new DOMParser().parseFromString(await response.text(),'text/html');
        const next = doc.querySelector('[data-auth-scene] [data-auth-content]');
        if (!next) { leaving = true; location.replace(destination.href); return; }
        const token = doc.querySelector('meta[name="csrf-token"]')?.content;
        if (token) document.querySelector('meta[name="csrf-token"]').content = token;
        if (mode === 'poll' && next.dataset.state === content.dataset.state && next.dataset.state === 'pending') return;
        if (mode === 'poll' && next.dataset.state === 'connect' && content.dataset.state === 'connect' && next.querySelector('[data-auth-poll-claim]') && content.querySelector('[data-auth-poll-claim]')) return;
        content.classList.add('is-changing');
        await wait(260);
        content.replaceChildren(...Array.from(next.childNodes).map(node => document.importNode(node,true)));
        content.dataset.state = next.dataset.state;
        if (mode === 'push' && destination.href !== location.href) history.pushState(null,'',destination.href);
        else if (destination.href !== location.href) history.replaceState(null,'',destination.href);
        scene.classList.toggle('rejected', next.dataset.state === 'rejected');
        if (next.dataset.state === 'pending') scene.classList.add('is-advancing');
        content.classList.remove('is-changing');
        tell('');
        document.dispatchEvent(new Event('tris:auth-content'));
        initWelcome();
    }
    async function run(url, options = {}, mode = 'push', button = null) {
        if (busy || leaving) return;
        busy = true; clearTimeout(poll);
        const original = button?.innerHTML;
        if (button) updateButton(button, button.dataset.busyText || 'Проверяем…');
        try { await load(url, options, mode); }
        catch (_) {
            if (mode !== 'poll') tell('Не удалось обновить экран. Проверь соединение. Можно повторить действие или открыть приложение заново.');
        } finally {
            if (button?.isConnected && !leaving) { button.innerHTML = original; button.disabled = false; }
            busy = false; schedule();
        }
    }
    window.trisAuthNavigate = async value => {
        if (busy || leaving) { location.replace(local(value).href); return; }
        busy = true; clearTimeout(poll);
        try { await load(value, {}, 'replace'); }
        catch (_) { leaving = true; location.replace(local(value).href); }
        finally { busy = false; schedule(); }
    };
    function schedule() {
        clearTimeout(poll);
        if (busy || leaving || document.hidden) return;
        const claim = content.querySelector('[data-auth-poll-claim]');
        if (content.dataset.state === 'pending') poll = setTimeout(() => run(location.href, {}, 'poll'), 5000);
        else if (claim) poll = setTimeout(() => run(claim.action, {method:'POST',body:new FormData(claim)}, 'poll'),5000);
    }
    function initWelcome() {
        const browser = content.querySelector('#browser-login');
        if (!browser || browser.dataset.initialized) return;
        browser.dataset.initialized = 'true';
        const native = content.querySelector('#tris-native-telegram');
        if (window.Capacitor?.getPlatform?.() === 'android' && native) return;
        const tg = window.Telegram?.WebApp;
        if (tg?.initData) {
            const button = browser.querySelector('button');
            updateButton(button, 'Проверяем вход…');
            fetch(browser.dataset.miniUrl, {method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},body:JSON.stringify({init_data:tg.initData})})
                .then(async res => {if(!res.ok) throw Error(); const data=await res.json(); await window.trisAuthNavigate(data.redirect);})
                .catch(() => { browser.querySelector('p').textContent = 'Не удалось войти через Telegram. Попробуй ещё раз.'; });
            return;
        }
        if (browser.dataset.bot) {
            browser.replaceChildren();
            const widget = document.createElement('script');
            widget.src='https://telegram.org/js/telegram-widget.js?22'; widget.async=true;
            widget.setAttribute('data-telegram-login',browser.dataset.bot);
            widget.setAttribute('data-auth-url',browser.dataset.widgetUrl);
            widget.setAttribute('data-size','large');widget.setAttribute('data-radius','999');widget.setAttribute('data-request-access','write');
            browser.append(widget);
        } else browser.querySelector('p').textContent='Для нативного входа запусти DEV APK с параметром -NativeTelegram.';
    }
    scene.addEventListener('click', event => {
        const link = event.target.closest('a[data-auth-link]');
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
        event.preventDefault(); run(link.href);
    });
    scene.addEventListener('submit', event => {
        const form = event.target;
        if (!form.matches('[data-auth-form]')) return;
        event.preventDefault();
        if (busy || leaving || !form.reportValidity()) return;
        run(form.action,{method:'POST',body:new FormData(form)},'push',event.submitter || form.querySelector('button[type="submit"]'));
    });
    window.addEventListener('popstate', () => { if (!busy && !leaving && routes.has(location.pathname)) run(location.href,{},'replace'); else location.reload(); });
    document.addEventListener('visibilitychange',schedule);
    scene.classList.toggle('rejected', content.dataset.state === 'rejected');
    if (content.dataset.state === 'pending') requestAnimationFrame(() => scene.classList.add('is-advancing'));
    initWelcome(); schedule();
})();
