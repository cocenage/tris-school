/* Academy stories: manual entry, isolated demonstrations, sequential server progress. */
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
        const config=JSON.parse(host.dataset.guideConfig),allSteps=config.steps;
        const slides=[...host.querySelectorAll('[data-story-slide]')],bars=[...host.querySelectorAll('[data-story-bar]')];
        if(!Array.isArray(allSteps)||allSteps.length!==12||slides.length!==6)throw Error('Unexpected Academy story contract');
        const boundaries=[2,4,7,11,11,12];
        const get=k=>host.querySelector('[data-guide-'+k+']');
        const next=get('next'),back=get('back'),article=get('article'),error=get('error'),closeButton=get('close');
        const scroll=host.querySelector('[data-story-scroll]');
        let progress=Math.max(0,Math.min(allSteps.length,Number(config.progress)||0));
        let current=0,opened=false,replay=false,finishing=false,saving=null,wanted=progress,disposed=false,priorFocus=null,gesture=null,controller=null,session=0;
        const showError=s=>{error.textContent=s;error.hidden=!s;};
        const resumeIndex=()=>progress>=12?0:progress>=11?4:Math.max(0,boundaries.findIndex(n=>n>progress));
        function render(){
            slides.forEach((slide,i)=>{slide.hidden=i!==current;});
            bars.forEach((bar,i)=>{bar.dataset.state=i<current?'done':i===current?'current':'later';});
            get('progress').textContent=(current+1)+' / '+slides.length;
            back.disabled=current===0||finishing;
            next.disabled=finishing;
            article.disabled=finishing;
            article.hidden=current!==slides.length-1;
            next.textContent=finishing?'Сохраняем…':current===slides.length-1?'Готово':'Далее';
            scroll.scrollTop=0;
        }
        async function flush(){
            if(replay||progress>=wanted)return true;
            if(saving)return saving;
            saving=(async()=>{
                try{
                    while(!disposed&&progress<wanted){
                        const expected=progress+1;
                        controller=new AbortController();
                        const timeout=setTimeout(()=>controller?.abort(),10000);
                        try{
                            const response=await fetch(config.endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content||''},body:JSON.stringify({lesson:allSteps[progress].id})});
                            const data=await response.json();
                            if(!response.ok||!data.ok||!Number.isInteger(data.progress)||data.progress<expected||data.progress>allSteps.length)throw Error('unconfirmed');
                            progress=data.progress;
                            if(data.complete)window.dispatchEvent(new Event('tris:academy-guide-completed'));
                        }finally{clearTimeout(timeout);controller=null;}
                    }
                    if(!disposed)showError('');
                    return !disposed&&progress>=wanted;
                }catch{
                    if(!disposed)showError('Прогресс пока не сохранён. Можно продолжить просмотр или повторить сохранение в конце.');
                    return false;
                }finally{saving=null;}
            })();
            return saving;
        }
        function start(){
            if(opened||disposed)return;
            replay=progress>=allSteps.length;
            current=resumeIndex();wanted=progress;finishing=false;
            disposePageHint();
            const u=urlNow();u.searchParams.delete('guide');u.searchParams.delete('guide_step');history.replaceState(history.state,'',u.pathname+u.search+u.hash);
            priorFocus=document.activeElement;host.hidden=false;
            try{host.showModal();}catch{host.hidden=true;showError('Не удалось открыть обучение.');return;}
            opened=true;session++;showError('');render();next.focus({preventScroll:true});
        }
        function close(notify=true){
            if(!opened)return;
            opened=false;finishing=false;gesture=null;
            host.close();host.hidden=true;
            if(notify){window.dispatchEvent(new Event('tris:academy-guide-closed'));priorFocus?.focus?.({preventScroll:true});}
        }
        function move(delta){
            if(!opened||finishing)return;
            if(delta>0&&current<slides.length-1){
                wanted=Math.max(wanted,boundaries[current]);current++;render();void flush();
            }else if(delta<0&&current>0){current--;render();}
        }
        async function finish(readArticle=false){
            if(!opened||finishing||current!==slides.length-1)return;
            const ownSession=session;
            finishing=true;wanted=allSteps.length;render();
            const ok=await flush();
            if(disposed||!opened||session!==ownSession)return;
            finishing=false;render();
            if(!ok){showError('Не удалось сохранить обучение. Нажми «Готово» ещё раз или закрой его и продолжи позже.');return;}
            close();
            if(readArticle){const u=new URL(config.release,location.origin);if(u.origin===location.origin)location.assign(u.href);}
        }
        const onNext=()=>current===slides.length-1?finish():move(1);
        const onBack=()=>move(-1),onArticle=()=>finish(true),onClose=()=>close();
        const onCancel=e=>{e.preventDefault();close();};
        const onKey=e=>{if(e.key==='ArrowRight'){e.preventDefault();move(1);}else if(e.key==='ArrowLeft'){e.preventDefault();move(-1);}};
        const onDown=e=>{if(e.isPrimary&&e.button===0&&!e.target.closest('button,a'))gesture={id:e.pointerId,x:e.clientX,y:e.clientY};};
        const onUp=e=>{if(gesture?.id!==e.pointerId)return;const dx=e.clientX-gesture.x,dy=e.clientY-gesture.y;gesture=null;if(Math.abs(dx)>=65&&Math.abs(dx)>Math.abs(dy)*1.5)move(dx<0?1:-1);};
        const onPointerCancel=()=>{gesture=null;};
        next.addEventListener('click',onNext);back.addEventListener('click',onBack);article.addEventListener('click',onArticle);closeButton.addEventListener('click',onClose);
        host.addEventListener('cancel',onCancel);host.addEventListener('keydown',onKey);
        scroll.addEventListener('pointerdown',onDown);scroll.addEventListener('pointerup',onUp);scroll.addEventListener('pointercancel',onPointerCancel);
        return {host,start,isOpen:()=>opened,dispose(){
            close(false);disposed=true;controller?.abort();
            next.removeEventListener('click',onNext);back.removeEventListener('click',onBack);article.removeEventListener('click',onArticle);closeButton.removeEventListener('click',onClose);
            host.removeEventListener('cancel',onCancel);host.removeEventListener('keydown',onKey);
            scroll.removeEventListener('pointerdown',onDown);scroll.removeEventListener('pointerup',onUp);scroll.removeEventListener('pointercancel',onPointerCancel);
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
