/* Academy live tour: real pages and controls, manual entry and server progress. */
(() => {
    'use strict';
    if (window.__trisNativeAcademyGuide) return;
    window.__trisNativeAcademyGuide=true;
    let active=null,pageHint=null;
    const seenHints=new Set();
    const urlNow=()=>new URL(location.href);
    const visible=el=>{
        if(!el||el.closest('[hidden],[inert]')||getComputedStyle(el).visibility==='hidden')return false;
        const r=el.getBoundingClientRect();
        return r.width>0&&r.height>0&&r.bottom>0&&r.top<innerHeight&&r.right>0&&r.left<innerWidth;
    };
    function create(host) {
        const config=JSON.parse(host.dataset.guideConfig),steps=config.steps;
        if(!Array.isArray(steps)||!steps.length)throw Error('Empty Academy tour');
        const get=k=>host.querySelector('[data-guide-'+k+']');
        const card=get('card'),next=get('next'),back=get('back'),article=get('article'),error=get('error'),closeButton=get('close');
        let progress=Math.max(0,Math.min(steps.length,Number(config.progress)||0));
        let current=0,opened=false,replay=false,busy=false,disposed=false,moving=false,controller=null,timer=null,session=0;
        const showError=s=>{error.textContent=s;error.hidden=!s;};
        const stopDemo=()=>window.dispatchEvent(new Event('tris:guide-quick-close'));
        const targetFor=step=>[step.target,step.fallback].filter(Boolean).map(id=>document.querySelector('[data-guide-target="'+id+'"]')).find(visible);
        function position(){
            if(!opened||moving)return;
            const step=steps[current],target=targetFor(step);
            const r=target?.getBoundingClientRect();
            const vh=window.visualViewport?.height||innerHeight,vw=window.visualViewport?.width||innerWidth;
            const h=card.offsetHeight;
            // Keep the real target visible when possible; never block advancement on a missing target.
            const topSpace=r?r.top-12:0,bottomSpace=r?vh-r.bottom-80:vh-80;
            const top=step.id==='quick-actions'||step.id==='tasks'||step.id==='widgets'||(r&&topSpace>=h&&topSpace>bottomSpace);
            host.dataset.position=top?'top':'bottom';
            host.style.setProperty('--tris-tour-width',Math.min(420,Math.max(0,vw-24))+'px');
        }
        function demonstrate(){
            clearTimeout(timer);
            stopDemo();
            const step=steps[current];
            let attempts=0;
            const apply=()=>{
                if(!opened||moving||disposed||steps[current]!==step)return;
                attempts++;
                window.dispatchEvent(new CustomEvent('guide-step-target',{detail:step.target}));
                if(step.id==='quick-actions'){
                    const event=new CustomEvent('tris:guide-quick-open',{detail:{target:'academy-focus'},cancelable:true});
                    if(!window.dispatchEvent(event)) {position();return;}
                }
                position();
                // Vue/Vite may mount after the classic guide script on a fresh page.
                if(attempts<8)timer=setTimeout(apply,180);
            };
            apply();
        }
        function navigateTo(step,index){
            const u=new URL(step.url||config.home,location.origin);
            if(u.origin!==location.origin){showError('Не удалось открыть раздел.');return false;}
            if(u.pathname===location.pathname)return false;
            u.searchParams.set('guide','1');u.searchParams.set('guide_step',String(index));
            // A plain document transition works in the mobile WebView even if Livewire is not mounted yet.
            moving=true;stopDemo();clearTimeout(timer);
            try{location.assign(u.href);return true;}catch{moving=false;showError('Не удалось открыть раздел.');return false;}
        }
        function render(){
            const step=steps[current];
            if(navigateTo(step,current))return;
            get('chapter').textContent=step.chapter||'TRIS Academy';
            get('progress').textContent=(current+1)+' / '+steps.length;
            get('track').style.width=((current+1)/steps.length*100)+'%';
            const final=current===steps.length-1;
            const cap=window.Capacitor;
            const widgetsAvailable=!!document.querySelector('[data-tris-widget-session]')&&!!(cap?.Plugins?.TrisWidgets||cap?.isPluginAvailable?.('TrisWidgets'));
            get('title').textContent=final&&!widgetsAvailable?'Всё готово':step.title;
            get('text').textContent=final&&!widgetsAvailable?'Ты познакомился с Академией. На поддерживаемой Android-сборке доступны три виджета. Подробности — в статье.':step.text;
            back.disabled=current===0||busy;
            next.disabled=busy;
            next.textContent=busy?'Сохраняем…':final?'Готово':'Далее';
            article.disabled=busy;article.hidden=!final;
            showError('');position();demonstrate();
        }
        async function acknowledge(count){
            if(replay||progress>=count)return true;
            try{
                while(!disposed&&progress<count){
                    const expected=progress+1;
                    controller=new AbortController();
                    const timeout=setTimeout(()=>controller?.abort(),6000);
                    try{
                        const response=await fetch(config.endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content||''},body:JSON.stringify({lesson:steps[progress].id})});
                        const data=await response.json();
                        if(!response.ok||!data.ok||!Number.isInteger(data.progress)||data.progress<expected||data.progress>steps.length)throw Error('unconfirmed');
                        progress=data.progress;
                        if(data.complete)window.dispatchEvent(new Event('tris:academy-guide-completed'));
                    }finally{clearTimeout(timeout);controller=null;}
                }
                return !disposed&&progress>=count;
            }catch{return false;}
        }
        function start(requested=null){
            if(opened||disposed)return;
            replay=progress>=steps.length;
            current=Number.isInteger(requested)&&requested>=0&&requested<steps.length&&(replay||requested<=progress)?requested:(replay?0:Math.min(progress,steps.length-1));
            const u=urlNow();u.searchParams.delete('guide');u.searchParams.delete('guide_step');history.replaceState(history.state,'',u.pathname+u.search+u.hash);
            disposePageHint();
            opened=true;moving=false;busy=false;session++;host.hidden=false;
            document.documentElement.setAttribute('data-tris-live-tour','');
            render();
        }
        function close(notify=true){
            if(!opened)return;
            opened=false;moving=false;busy=false;session++;clearTimeout(timer);controller?.abort();stopDemo();host.hidden=true;
            document.documentElement.removeAttribute('data-tris-live-tour');
            if(notify)window.dispatchEvent(new Event('tris:academy-guide-closed'));
        }
        async function advance(readArticle=false){
            if(!opened||moving||busy)return;
            const ownSession=session;
            busy=true;back.disabled=next.disabled=article.disabled=true;next.textContent='Сохраняем…';showError('');
            const ok=await acknowledge(current+1);
            if(disposed||!opened||session!==ownSession)return;
            busy=false;back.disabled=current===0;next.disabled=article.disabled=false;
            next.textContent=current===steps.length-1?'Готово':'Далее';
            if(!ok){showError('Не удалось сохранить шаг. Можно повторить или закрыть обучение.');return;}
            if(current===steps.length-1){
                close();
                if(readArticle){const u=new URL(config.release,location.origin);if(u.origin===location.origin)location.assign(u.href);}
                return;
            }
            current++;render();
        }
        const onNext=()=>advance(),onBack=()=>{if(opened&&!moving&&!busy&&current>0){current--;render();}},onArticle=()=>advance(true),onClose=()=>close();
        const onKey=e=>{if(opened&&e.key==='Escape'){e.preventDefault();close();}};
        next.addEventListener('click',onNext);back.addEventListener('click',onBack);article.addEventListener('click',onArticle);closeButton.addEventListener('click',onClose);
        window.addEventListener('keydown',onKey);window.addEventListener('resize',position);window.visualViewport?.addEventListener('resize',position);
        const observer=typeof ResizeObserver==='function'?new ResizeObserver(position):null;observer?.observe(card);
        return {host,start,isOpen:()=>opened,dispose(){
            close(false);disposed=true;controller?.abort();observer?.disconnect();
            next.removeEventListener('click',onNext);back.removeEventListener('click',onBack);article.removeEventListener('click',onArticle);closeButton.removeEventListener('click',onClose);
            window.removeEventListener('keydown',onKey);window.removeEventListener('resize',position);window.visualViewport?.removeEventListener('resize',position);
        }};
    }
    function revealRelease(){
        if(location.hash!=='#academy-release')return;
        const article=document.getElementById('academy-release');
        if(!article||article.dataset.guideReleaseRevealed)return;
        article.dataset.guideReleaseRevealed='1';
        window.dispatchEvent(new Event('tris:menu-entry'));
        let attempts=0;
        const scroll=()=>{
            if(!article.isConnected||location.hash!=='#academy-release')return;
            if(article.getBoundingClientRect().height>0){article.scrollIntoView({block:'start',behavior:'auto'});return;}
            if(++attempts<20)setTimeout(scroll,100);
        };
        requestAnimationFrame(()=>requestAnimationFrame(scroll));
    }
    function disposePageHint(){pageHint?.dispose();pageHint=null;}
    function syncPageHint(trigger='entry'){
        const node=[...document.querySelectorAll('[data-tris-page-hint]')].find(el=>el.dataset.hintTrigger===trigger&&!seenHints.has(el.dataset.hintUser+':'+el.dataset.hintKey));
        if(!node||active?.isOpen()||location.hash==='#academy-release')return;
        if(pageHint?.node===node)return;
        disposePageHint();
        let saving=false,disposed=false;
        const key=node.dataset.hintKey,done=node.querySelector('[data-hint-done]'),close=node.querySelector('[data-hint-close]'),error=node.querySelector('[data-hint-error]');
        function place(){
            if(disposed||node.hidden)return;
            const el=document.querySelector('[data-guide-target="'+node.dataset.hintTarget+'"]');
            const r=visible(el)?el.getBoundingClientRect():null;
            const vw=window.visualViewport?.width||innerWidth,vh=window.visualViewport?.height||innerHeight;
            const width=Math.min(320,vw-28),height=node.offsetHeight;
            const top=r&&r.top>height+24?Math.max(14,r.top-height-12):14;
            Object.assign(node.style,{left:Math.max(14,(vw-width)/2)+'px',top:Math.min(top,Math.max(14,vh-height-14))+'px'});
        }
        async function dismiss(){
            if(saving||disposed)return;
            saving=true;done.disabled=close.disabled=true;error.hidden=true;
            try{
                const response=await fetch(node.dataset.hintEndpoint,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content||''},body:JSON.stringify({guide_key:key})});
                const data=await response.json();if(!response.ok||!data.ok)throw Error('unconfirmed');
                seenHints.add(node.dataset.hintUser+':'+key);node.hidden=true;
            }catch{if(!disposed)error.hidden=false;}finally{saving=false;done.disabled=close.disabled=false;}
        }
        const observer=typeof ResizeObserver==='function'?new ResizeObserver(place):null;
        pageHint={node,dispose(){disposed=true;node.hidden=true;observer?.disconnect();done.removeEventListener('click',dismiss);close.removeEventListener('click',dismiss);window.removeEventListener('resize',place);window.visualViewport?.removeEventListener('resize',place);}};
        done.addEventListener('click',dismiss);close.addEventListener('click',dismiss);window.addEventListener('resize',place);window.visualViewport?.addEventListener('resize',place);
        node.hidden=false;place();observer?.observe(node);
    }
    function sync(){
        revealRelease();
        const host=document.querySelector('[data-tris-academy-guide][data-guide-config]');
        if(active?.host!==host){active?.dispose();active=null;if(host){try{active=create(host);}catch(e){console.error('Academy guide init',e);}}}
        if(!active){syncPageHint();return;}
        const u=urlNow();if(u.searchParams.get('guide')==='1'){const s=u.searchParams.get('guide_step');try{sessionStorage.removeItem(host.dataset.guideEntryKey);}catch{}active.start(s!==null&&/^\d+$/.test(s)?Number(s):null);return;}
        try{const raw=sessionStorage.getItem(host.dataset.guideEntryKey);sessionStorage.removeItem(host.dataset.guideEntryKey);const intent=raw?JSON.parse(raw):null;if(intent&&Date.now()-intent.stamp>=0&&Date.now()-intent.stamp<60000)active.start(Number.isInteger(intent.current)?intent.current:null);}catch{}
        syncPageHint();
    }
    document.addEventListener('click',e=>{
        const link=e.target.closest?.('[data-tris-guide-launch]');
        if(!link||!active||e.defaultPrevented||e.button!==0||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey)return;
        e.preventDefault();active.start();
    });
    document.addEventListener('focusin',e=>{if(e.target.matches?.('[data-guide-target="academy-search-field"] input'))syncPageHint('search');});
    window.addEventListener('open-tris-guide',e=>{sync();if(active){e.preventDefault();disposePageHint();active.start();}});
    document.addEventListener('livewire:navigating',()=>{disposePageHint();active?.dispose();active=null;});
    document.addEventListener('livewire:navigated',sync);
    window.addEventListener('pagehide',()=>{disposePageHint();active?.dispose();active=null;});window.addEventListener('pageshow',sync);
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',sync,{once:true});else sync();
})();
