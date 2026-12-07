/* Academy onboarding: use real controls, not simulated navigation or acknowledgements. */
(() => {
    'use strict';
    if (window.__trisNativeAcademyGuide) return;
    window.__trisNativeAcademyGuide=true;
    let active=null,pageHint=null;
    const seenHints=new Set();
    const urlNow=()=>new URL(location.href);
    const rect=(el,x,y,w,h)=>Object.assign(el.style,{left:x+'px',top:y+'px',width:Math.max(0,w)+'px',height:Math.max(0,h)+'px'});
    const visible=el=>{
        if(!el||el.closest('[hidden],[inert]')||getComputedStyle(el).visibility==='hidden')return false;
        const r=el.getBoundingClientRect();
        return r.width>0&&r.height>0&&r.bottom>0&&r.top<innerHeight&&r.right>0&&r.left<innerWidth;
    };
    function create(host) {
        const config=JSON.parse(host.dataset.guideConfig),allSteps=config.steps;
        if(!Array.isArray(allSteps)||allSteps.length!==12)throw Error('Unexpected Academy guide contract');
        // Keep the existing server acknowledgement IDs, but teach the section map
        // on Focus; contextual section lessons have their own independent keys.
        const steps=[...allSteps.slice(0,4),
            {id:'overview',chapter:'Навигация',title:'Куда перейти',text:'Нажатие открывает раздел, удержание — быстрые действия.',target:'academy-navigation'},
            allSteps[11]];
        const boundaries=[1,2,3,4,11,12];
        const get=k=>host.querySelector('[data-guide-'+k+']'),card=get('card'),mark=get('highlight'),next=get('next'),back=get('back'),error=get('error'),panes=[...host.querySelectorAll('[data-guide-pane]')];
        const routes=Object.fromEntries(allSteps.map(s=>[s.id,new URL(s.url||config.home,location.origin).pathname]));
        const dock=id=>document.querySelector('[data-guide-target="'+id+'"]');
        const quickMenu=()=>document.getElementById(dock('academy-focus')?.dataset.dockQuick||'');
        const openedQuick=()=>dock('academy-focus')?.getAttribute('aria-expanded')==='true'&&visible(quickMenu());
        const anchorTo=(root,path)=>[...(root?.querySelectorAll('a[href]')||[])].find(a=>new URL(a.href,location.href).pathname===path&&visible(a));
        const field=()=>dock('academy-search-field')?.querySelector('input');
        const sources={requests:'focus',checks:'requests',knowledge:'checks',search:'knowledge',apartments:'search',menu:'apartments',profile:'menu',widgets:'profile'};
        const navTargets={requests:'academy-requests',checks:'academy-checks',knowledge:'academy-base',menu:'academy-search'};
        let progress=Math.max(0,Math.min(allSteps.length,Number(config.progress)||0)),current=0,opened=false,saving=false,replay=false,timer,observer,previousFocus,held=false,searched=false,practiced=false,calendarShown=false,swipe=null,waited=0,retry=false,pendingRetry=null,dockState=null;
        const showError=s=>{error.textContent=s;error.hidden=!s;};
        const lesson=()=>steps[current];
        const same=path=>location.pathname===path;
        function go(path,index){
            const u=new URL(path,location.origin);
            if(u.origin!==location.origin)return;
            u.searchParams.set('guide','1');u.searchParams.set('guide_step',String(index));
            if(window.Livewire?.navigate)window.Livewire.navigate(u.href);
            else location.assign(u.href);
        }
        // Each action lesson starts on the preceding page. Resume can start there too.
        function sourceFor(){return routes.focus;}
        function allowedPage(){return same(routes.focus);}
        function action(){
            const s=lesson(),id=s.id;
            if(id==='planner')return {kind:'planner',el:dock('academy-planner'),text:'Нажми на большую дату. Здесь твой план на день.'};
            if(id==='tasks'){
                if(!practiced)return {kind:'practice',el:null,text:'Свайп вправо завершает обычную задачу, влево открывает привязанный чат. Попробуй на примере.'};
                if(calendarShown)return {kind:'calendar-return',el:dock('academy-planner'),text:'Здесь рабочий график. Нажми дату, чтобы вернуться в Фокус.'};
                const group=dock('academy-tasks');
                const buttons=[...(group?.querySelectorAll('button')||[])];
                const el=buttons.find(b=>b.textContent.trim()==='Календарь')||buttons[0];
                return {kind:'tasks',el,text:el?.textContent.trim()==='Календарь'?'Нажми «Календарь»: здесь твой рабочий график.':'Нажми «Задачи», чтобы вернуться к списку.'};
            }
            if(id==='quick-actions')return {kind:'hold',el:held&&openedQuick()?quickMenu():dock('academy-focus'),text:held?'Так работает удержание каждой кнопки. Нажми вне меню, чтобы закрыть.':'Удерживай Трис. Отпусти палец на кнопке, когда появится меню.'};
            if(id==='overview')return {kind:'read',el:document.querySelector('.tris-dock-scroll')||dock('academy-focus'),text:s.text};
            if(navTargets[id])return {kind:'nav',el:dock(navTargets[id]),path:routes[id],text:s.text+' Нажми выделенную кнопку.'};
            if(id==='search'){
                if(!same(routes.search))return {kind:'nav',el:dock('academy-search'),path:routes.search,stay:true,text:'Нажми «Меню» в нижней навигации, чтобы открыть поиск.'};
                if(searched)return {kind:'search-exit',el:field(),path:routes.search,text:'Ищи по названию или слову. Например, «инвентарь». Можно попробовать поиск или вернуться к карточкам.'};
                return {kind:'search-input',el:field(),text:'Нажми на строку поиска: здесь можно найти почти всё в Академии.'};
            }
            if(id==='apartments'){
                if(!same(routes.search))return {kind:'nav',el:dock('academy-search'),path:routes.search,stay:true,text:'Нажми «Меню», чтобы найти карточку квартир.'};
                return {kind:'nav',el:anchorTo(dock('academy-menu-cards'),routes.apartments),path:routes.apartments,text:'Нажми «Квартиры». Здесь карточки, адреса и доступные материалы.'};
            }
            if(id==='profile'){
                const name=anchorTo(document.querySelector('[data-guide-target="academy-focus-content"]'),routes.profile);
                const link=anchorTo(quickMenu(),routes.profile);
                if(openedQuick()&&link)return {kind:'nav',el:link,path:routes.profile,text:'Теперь нажми «Профиль» в открытом меню быстрых действий.'};
                if(name)return {kind:'nav',el:name,path:routes.profile,text:'Нажми на своё имя, чтобы открыть профиль.'};
                return {kind:'profile-hold',el:dock('academy-focus'),text:'Удерживай Трис, затем отпусти и нажми «Профиль» в настоящем меню.'};
            }
            if(id==='widgets')return {kind:'finish',el:null,text:s.text};
            return {kind:'read',el:dock(s.target)||dock(s.fallback),text:s.text};
        }
        function syncCopy(a){
            const s=lesson(),cap=window.Capacitor,native=!!document.querySelector('[data-tris-widget-session]')&&!!(cap?.Plugins?.TrisWidgets||cap?.isPluginAvailable?.('TrisWidgets')),finish=a.kind==='finish';
            get('chapter').textContent=s.chapter||'';
            get('title').textContent=finish?'Теперь ты знаешь Академию!':s.title;
            const copy=finish&&!native?'Ты знаешь, где находятся основные инструменты.':a.text;
            if(get('text').textContent!==copy)get('text').textContent=copy;
            get('progress').textContent=(current+1)+' / '+steps.length;
            back.hidden=current===0||finish;back.disabled=saving;
            next.hidden=finish||(a.kind!=='read'&&a.kind!=='search-exit'&&!retry&&!pendingRetry);
            next.disabled=saving;
            next.textContent=pendingRetry?'Повторить сохранение':retry?'Повторить':a.kind==='search-exit'?'К карточкам':s.id==='overview'?'Понятно':'Начать';
            const map=get('overview');if(map)map.hidden=s.id!=='overview';
            get('finish').hidden=!finish;
            get('article').disabled=get('done').disabled=saving;
            // Keep the real application visible; the only mock is the OS widget explanation.
            for(const demo of host.querySelectorAll('[data-guide-demo]'))demo.hidden=!((a.kind==='practice'&&demo.dataset.guideDemo==='swipe')||(finish&&native&&demo.dataset.guideDemo==='widgets'));
        }
        function center(pass=false){
            rect(panes[0],0,0,innerWidth,innerHeight);
            panes.slice(1).forEach(p=>rect(p,0,0,0));
            panes.forEach(p=>p.style.pointerEvents=pass?'none':'auto');
            mark.hidden=true;Object.assign(card.style,{left:'50%',top:'50%',maxHeight:'calc(100dvh - 32px)',transform:'translate(-50%,-50%)'});
        }
        function position(){
            if(!opened||!host.isConnected)return;
            const a=action(),el=a.el;
            syncCopy(a);
            if(!visible(el)){center(a.kind==='search-exit');return;}
            const r=el.getBoundingClientRect(),w=innerWidth,h=innerHeight,l=Math.max(0,r.left-6),t=Math.max(0,r.top-6),rr=Math.min(w,r.right+6),b=Math.min(h,r.bottom+6);
            const pass=a.kind==='search-exit'||(openedQuick()&&(lesson().id==='quick-actions'||lesson().id==='profile'));
            panes.forEach(p=>p.style.pointerEvents=pass?'none':'auto');
            rect(panes[0],0,0,w,t);rect(panes[1],0,b,w,h-b);rect(panes[2],0,t,l,b-t);rect(panes[3],rr,t,w-rr,b-t);rect(mark,l,t,rr-l,b-t);mark.hidden=false;
            const cw=Math.min(320,w-28),below=h-b-28,above=t-28,preferBelow=below>=above,room=Math.max(below,above);
            card.style.maxHeight=Math.max(96,room)+'px';
            const ch=card.offsetHeight;
            Object.assign(card.style,{left:Math.max(16,Math.min(w-cw-16,(l+rr-cw)/2))+'px',top:Math.max(12,Math.min(h-ch-12,preferBelow?b+12:t-ch-12))+'px',transform:'none'});
        }
        function render(){
            clearTimeout(timer);
            if(!opened)return;
            const s=lesson();
            if(!allowedPage(s)){go(sourceFor(s),current);return;}
            held=false;searched=false;practiced=false;calendarShown=false;swipe=null;get('practice').style.transform='';retry=false;pendingRetry=null;waited=0;
            showError('');
            if(s.id==='focus'||s.id==='planner'||s.id==='tasks'||s.id==='quick-actions')window.dispatchEvent(new CustomEvent('guide-step-target',{detail:s.target}));
            // An immersive page can have a hidden dock. Reveal it only while guiding.
            const shell=document.querySelector('.tris-app-shell');
            if(shell?.getAttribute('data-dock-hidden')==='true'){
                dockState=shell;shell.removeAttribute('data-dock-hidden');
            }
            function seek(){
                if(!opened||!host.isConnected)return;
                const a=action();
                if(visible(a.el)){waited=0;if(retry){retry=false;showError('');}}
                else if(!['read','search-exit','practice','finish'].includes(a.kind)&&++waited===35){retry=true;showError('Элемент пока не появился. Повтори загрузку шага.');}
                position();
                timer=setTimeout(seek,200);
            }
            seek();
        }
        function start(requested=null){
            if(opened||saving)return;
            replay=progress>=allSteps.length;
            const resume=replay?0:Math.max(0,boundaries.findIndex(end=>end>progress));
            current=Number.isInteger(requested)&&requested>=0&&requested<steps.length&&(replay||requested<=resume)?requested:resume;
            const u=urlNow();u.searchParams.delete('guide');u.searchParams.delete('guide_step');history.replaceState(history.state,'',u.pathname+u.search+u.hash);
            opened=true;previousFocus=document.activeElement;host.hidden=false;host.style.pointerEvents='none';
            render();
            if(typeof ResizeObserver==='function'){observer=new ResizeObserver(position);observer.observe(card);}
        }
        function close(notify=true){
            if(!opened)return;
            opened=false;clearTimeout(timer);observer?.disconnect();observer=null;host.hidden=true;
            if(dockState?.isConnected)dockState.setAttribute('data-dock-hidden','true');
            dockState=null;
            if(notify){window.dispatchEvent(new Event('tris:academy-guide-closed'));previousFocus?.focus?.({preventScroll:true});}
        }
        async function advance(destination=null){
            if(!opened||saving)return;
            if(!replay&&progress<boundaries[current]){
                saving=true;pendingRetry=null;next.disabled=back.disabled=true;showError('');
                try{
                    while(progress<boundaries[current]){
                        const expected=progress+1;
                        const response=await fetch(config.endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content||''},body:JSON.stringify({lesson:allSteps[progress].id})}),data=await response.json();
                        if(!response.ok||!data.ok||!Number.isInteger(data.progress)||data.progress<expected||data.progress>allSteps.length)throw Error('unconfirmed');
                        progress=data.progress;if(data.complete)window.dispatchEvent(new Event('tris:academy-guide-completed'));
                    }
                }catch{
                    showError('Не удалось сохранить шаг. Повтори действие.');
                    pendingRetry={destination};syncCopy(action());return;
                }finally{saving=false;next.disabled=back.disabled=false;}
            }
            if(!opened)return;
            if(current===steps.length-1){close();if(destination===config.release){const u=new URL(config.release,location.origin);if(u.origin===location.origin)location.assign(u.href);}return;}
            current++;
            if(destination&&!same(destination)){go(destination,current);return;}
            render();
        }
        function selectNavigation(link){
            if(!opened)return false;
            const a=action(),url=new URL(link.href,location.href);
            if(url.origin!==location.origin)return false;
            if(saving)return true;
            if(a.kind==='search-exit'&&url.pathname===routes.search){finishSearch();return true;}
            // Quick-menu selection is evaluated by destination, because the dock closes
            // the menu before emitting its navigation event.
            if(lesson().id==='profile'&&url.pathname===routes.profile){advance(routes.profile);return true;}
            if(lesson().id==='profile'&&url.pathname===routes.focus){go(routes.focus,current);return true;}
            if(a.kind==='nav'&&url.pathname===a.path){
                if(a.stay){go(a.path,current);return true;}
                advance(a.path);return true;
            }
            showError('Сначала выполни выделенное действие.');
            return true;
        }
        function onDockNavigate(e){if(opened&&e.detail?.link&&selectNavigation(e.detail.link))e.preventDefault();}
        function onClick(e){
            if(!opened||host.contains(e.target))return;
            const a=action(),link=e.target.closest?.('a[href]');
            if(link){
                // Dock quick links and menu items are handled by the actual dock engine.
                if(link.matches('[data-dock-quick],[data-tris-menu-entry]')||link.closest('[data-dock-quick-menu]'))return;
                if(selectNavigation(link)){e.preventDefault();e.stopImmediatePropagation();}
                return;
            }
            if(saving)return;
            if(['planner','tasks','calendar-return'].includes(a.kind)&&a.el?.contains(e.target)){
                const id=lesson().id;
                // Let Vue receive the real click before checking its resulting state.
                setTimeout(()=>{
                    if(!opened||lesson().id!==id)return;
                    const expanded=dock('academy-planner')?.getAttribute('aria-expanded');
                    if(a.kind==='planner'&&expanded!=='true')return;
                    if(a.kind==='tasks'){calendarShown=true;position();return;}
                    if(a.kind==='calendar-return'&&expanded!=='false')return;
                    advance();
                },80);
            }
        }
        function onSearchFocus(e){
            if(opened&&!saving&&lesson().id==='search'&&e.target===field()&&!searched){searched=true;position();}
        }
        function finishSearch(){
            if(saving)return;
            field()?.blur();window.dispatchEvent(new Event('tris:menu-entry'));advance();
        }
        const practice=get('practice');
        function completePractice(){if(!opened||lesson().id!=='tasks'||practiced)return;practiced=true;swipe=null;practice.style.transform='';position();}
        function practiceDown(e){if(!e.isPrimary||e.button!==0||action().kind!=='practice')return;swipe={id:e.pointerId,x:e.clientX,y:e.clientY};practice.setPointerCapture?.(e.pointerId);}
        function practiceMove(e){if(swipe?.id!==e.pointerId)return;practice.style.transform='translateX('+Math.max(0,Math.min(160,e.clientX-swipe.x))+'px)';}
        function practiceEnd(e){if(swipe?.id!==e.pointerId)return;const ok=e.clientX-swipe.x>=55&&Math.abs(e.clientY-swipe.y)<70;swipe=null;practice.style.transform='';if(ok)completePractice();}
        function practiceCancel(){swipe=null;practice.style.transform='';}
        function practiceClick(e){if(e.detail===0)completePractice();}
        function onQuickChange(){
            if(!opened)return;
            const id=lesson().id;
            if(id==='quick-actions'){
                if(openedQuick()&&!held){held=true;position();}
                else if(held&&!openedQuick()&&!saving){held=false;advance();}
            }else if(id==='profile')position();
        }
        const mutation=new MutationObserver(onQuickChange);
        mutation.observe(document.body,{subtree:true,attributes:true,attributeFilter:['aria-expanded']});
        const onKey=e=>{if(opened&&e.key==='Escape'){if(lesson().id==='quick-actions'&&held||lesson().id==='profile'&&openedQuick())return;e.preventDefault();close();}};
        const onNext=()=>{if(pendingRetry){advance(pendingRetry.destination);}else if(retry){retry=false;render();}else if(action().kind==='search-exit')finishSearch();else if(action().kind==='read')advance();};
        const onBack=()=>{if(opened&&!saving&&current>0){current--;render();}},onClose=()=>{if(!saving)close();};
        const onArticle=()=>advance(config.release),onDone=()=>advance();
        next.addEventListener('click',onNext);back.addEventListener('click',onBack);get('close').addEventListener('click',onClose);
        get('article').addEventListener('click',onArticle);get('done').addEventListener('click',onDone);
        practice.addEventListener('pointerdown',practiceDown);practice.addEventListener('pointermove',practiceMove);practice.addEventListener('pointerup',practiceEnd);practice.addEventListener('pointercancel',practiceCancel);practice.addEventListener('click',practiceClick);
        window.addEventListener('keydown',onKey,true);window.addEventListener('resize',position);
        window.addEventListener('click',onClick,true);window.addEventListener('tris:before-dock-navigate',onDockNavigate);
        document.addEventListener('focusin',onSearchFocus,true);
        return {host,start,isOpen:()=>opened,dispose(){
            close(false);mutation.disconnect();next.removeEventListener('click',onNext);back.removeEventListener('click',onBack);get('close').removeEventListener('click',onClose);
            window.removeEventListener('keydown',onKey,true);window.removeEventListener('resize',position);window.removeEventListener('click',onClick,true);
            window.removeEventListener('tris:before-dock-navigate',onDockNavigate);document.removeEventListener('focusin',onSearchFocus,true);
            get('article').removeEventListener('click',onArticle);get('done').removeEventListener('click',onDone);
            practice.removeEventListener('pointerdown',practiceDown);practice.removeEventListener('pointermove',practiceMove);practice.removeEventListener('pointerup',practiceEnd);practice.removeEventListener('pointercancel',practiceCancel);practice.removeEventListener('click',practiceClick);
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
    document.addEventListener('focusin',e=>{if(e.target.matches?.('[data-guide-target="academy-search-field"] input'))syncPageHint('search');});
    window.addEventListener('open-tris-guide',e=>{sync();if(active){e.preventDefault();disposePageHint();active.start();}});
    document.addEventListener('livewire:navigating',()=>{disposePageHint();active?.dispose();active=null;});
    document.addEventListener('livewire:navigated',sync);
    window.addEventListener('pagehide',()=>{disposePageHint();active?.dispose();active=null;});window.addEventListener('pageshow',sync);
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',sync,{once:true});else sync();
})();
