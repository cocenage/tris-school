/* Native Academy Guide. A real link and URL are the entry contract. */
(() => {
    'use strict';
    if (window.__trisNativeAcademyGuide) return;
    window.__trisNativeAcademyGuide=true;
    let active=null;
    const urlNow=()=>new URL(location.href);
    const rect=(el,x,y,w,h)=>Object.assign(el.style,{left:x+'px',top:y+'px',width:Math.max(0,w)+'px',height:Math.max(0,h)+'px'});
    function create(host) {
        const config=JSON.parse(host.dataset.guideConfig), steps=config.steps;
        if(!Array.isArray(steps)||!steps.length)throw Error('Empty Academy guide');
        const get=k=>host.querySelector('[data-guide-'+k+']'), card=get('card'), mark=get('highlight'), next=get('next'), back=get('back'), error=get('error'), panes=[...host.querySelectorAll('[data-guide-pane]')];
        let progress=Math.max(0,Math.min(steps.length,Number(config.progress)||0)), current=0, opened=false,saving=false,replay=false,timer,attempts=0,locks=[],previousFocus,observer;
        const showError=s=>{error.textContent=s;error.hidden=!s;};
        function center(){rect(panes[0],0,0,innerWidth,innerHeight);panes.slice(1).forEach(p=>rect(p,0,0,0,0));mark.hidden=true;Object.assign(card.style,{left:'50%',top:'50%',transform:'translate(-50%,-50%)'});}
        function target(id){if(!id)return null;const el=document.querySelector('[data-guide-target="'+id+'"]'),r=el?.getBoundingClientRect();return r&&r.width>0&&r.height>0&&r.bottom>0&&r.top<innerHeight&&r.right>0&&r.left<innerWidth?el:null;}
        function position(){
            if(!opened||!host.isConnected)return;
            const s=steps[current],el=target(s.target)||(attempts>=5?target(s.fallback):null);
            if(!el){center();return;}
            const r=el.getBoundingClientRect(),w=innerWidth,h=innerHeight,l=Math.max(0,r.left-6),t=Math.max(0,r.top-6),rr=Math.min(w,r.right+6),b=Math.min(h,r.bottom+6);
            rect(panes[0],0,0,w,t);rect(panes[1],0,b,w,h-b);rect(panes[2],0,t,l,b-t);rect(panes[3],rr,t,w-rr,b-t);rect(mark,l,t,rr-l,b-t);mark.hidden=false;
            const cw=Math.min(340,w-32),ch=card.offsetHeight;
            Object.assign(card.style,{left:Math.max(16,Math.min(w-cw-16,(l+rr-cw)/2))+'px',top:Math.max(16,Math.min(h-ch-16,h-b>=t?b+12:t-ch-12))+'px',transform:'none'});
        }
        function quick(){
            const tabs=get('quick-tabs'),items=get('quick-items');
            tabs.replaceChildren();items.replaceChildren();
            const groups=[...document.querySelectorAll('[data-dock-quick]')].map(a=>({title:a.getAttribute('aria-label')||'Раздел',items:[...(document.getElementById(a.dataset.dockQuick)?.querySelectorAll('[role=menuitem]:not([hidden])')||[])].map(e=>e.textContent.trim().replace(/\s+/g,' ')).filter(Boolean)}));
            const select=i=>{[...tabs.children].forEach((b,j)=>b.setAttribute('aria-pressed',String(i===j)));items.replaceChildren();for(const text of groups[i]?.items||[]){const d=document.createElement('div'),s=document.createElement('span');s.textContent=text;d.append(s);items.append(d);}position();};
            groups.forEach((g,i)=>{const b=document.createElement('button');b.type='button';b.textContent=g.title;b.addEventListener('click',()=>select(i));tabs.append(b);});select(Math.max(0,groups.findIndex(g=>g.title==='Трис')));
        }
        function render(){
            clearTimeout(timer);
            if(!opened)return;
            const s=steps[current],u=new URL(s.url||config.home,location.origin);
            if(u.origin!==location.origin){showError('Не удалось открыть раздел.');return;}
            if(u.pathname!==location.pathname){u.searchParams.set('guide','1');u.searchParams.set('guide_step',String(current));location.assign(u.href);return;}
            const cap=window.Capacitor, native=!!document.querySelector('[data-tris-widget-session]')&&!!(cap?.Plugins?.TrisWidgets||cap?.isPluginAvailable?.('TrisWidgets')),finish=s.demo==='widgets'&&!native;
            get('chapter').textContent=s.chapter||'';get('title').textContent=finish?'Всё готово':s.title;get('text').textContent=finish?'Теперь ты знаешь основные возможности Академии.':s.text;
            get('progress').textContent=(current+1)+' / '+steps.length;back.hidden=current===0;next.textContent=current===steps.length-1?'Готово':'Далее';next.disabled=back.disabled=saving;showError('');
            for(const demo of host.querySelectorAll('[data-guide-demo]'))demo.hidden=finish||!demo.dataset.guideDemo.split(' ').includes(s.demo);
            if(s.demo==='quick')quick();
            attempts=0;center();window.dispatchEvent(new CustomEvent('guide-step-target',{detail:s.target}));
            const seek=()=>{if(!opened||!host.isConnected)return;attempts++;if(attempts===4&&!target(s.target))window.dispatchEvent(new CustomEvent('guide-step-target',{detail:s.target}));position();if(attempts<12)timer=setTimeout(seek,180);};seek();
        }
        function start(requested=null){
            if(opened||saving)return;
            replay=progress>=steps.length;
            current=Number.isInteger(requested)&&requested>=0&&requested<steps.length&&(replay||requested<=progress)?requested:(replay?0:Math.min(progress,steps.length-1));
            const u=urlNow();u.searchParams.delete('guide');u.searchParams.delete('guide_step');history.replaceState(history.state,'',u.pathname+u.search+u.hash);
            opened=true;previousFocus=document.activeElement;host.hidden=false;
            locks=[...document.querySelectorAll('.tris-app-shell > main,.tris-app-shell > header,.tris-app-shell > footer')].filter(el=>!el.contains(host)&&!el.inert);locks.forEach(el=>{el.inert=true;});
            render();next.focus({preventScroll:true});
            if(typeof ResizeObserver==='function'){observer=new ResizeObserver(position);observer.observe(card);}
        }
        function close(notify=true){
            if(!opened)return;opened=false;clearTimeout(timer);observer?.disconnect();observer=null;host.hidden=true;locks.forEach(el=>{el.inert=false;});locks=[];
            if(notify){window.dispatchEvent(new Event('tris:academy-guide-closed'));previousFocus?.focus?.({preventScroll:true});}
        }
        async function advance(){
            if(!opened||saving)return;
            if(!replay&&current>=progress){
                saving=true;next.disabled=back.disabled=true;showError('');
                try{const response=await fetch(config.endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content||''},body:JSON.stringify({lesson:steps[current].id})}),data=await response.json();if(!response.ok||!data.ok||!Number.isInteger(data.progress)||data.progress<current+1)throw Error('unconfirmed');progress=data.progress;if(data.complete)window.dispatchEvent(new Event('tris:academy-guide-completed'));}
                catch{showError('Не удалось сохранить шаг. Проверь подключение и повтори.');return;}finally{saving=false;next.disabled=back.disabled=false;}
            }
            if(!opened)return;if(current===steps.length-1){close();return;}current++;render();
        }
        const onKey=e=>{if(opened&&e.key==='Escape'){e.preventDefault();close();}};
        const onBack=()=>{if(opened&&!saving&&current>0){current--;render();}},onClose=()=>close();
        next.addEventListener('click',advance);back.addEventListener('click',onBack);get('close').addEventListener('click',onClose);window.addEventListener('keydown',onKey);window.addEventListener('resize',position);
        return {host,start,dispose(){close(false);next.removeEventListener('click',advance);back.removeEventListener('click',onBack);get('close').removeEventListener('click',onClose);window.removeEventListener('keydown',onKey);window.removeEventListener('resize',position);}};
    }
    function sync(){
        const host=document.querySelector('[data-tris-academy-guide][data-guide-config]');
        if(active?.host!==host){active?.dispose();active=null;if(host){try{active=create(host);}catch(e){console.error('Academy guide init',e);}}}
        if(!active)return;
        const u=urlNow();if(u.searchParams.get('guide')==='1'){const s=u.searchParams.get('guide_step');try{sessionStorage.removeItem(host.dataset.guideEntryKey);}catch{}active.start(s!==null&&/^\d+$/.test(s)?Number(s):null);return;}
        try{const raw=sessionStorage.getItem(host.dataset.guideEntryKey);sessionStorage.removeItem(host.dataset.guideEntryKey);const intent=raw?JSON.parse(raw):null;if(intent&&Date.now()-intent.stamp>=0&&Date.now()-intent.stamp<60000)active.start(Number.isInteger(intent.current)?intent.current:null);}catch{}
    }
    window.addEventListener('open-tris-guide',e=>{sync();if(active){e.preventDefault();active.start();}});
    document.addEventListener('livewire:navigating',()=>{active?.dispose();active=null;});
    document.addEventListener('livewire:navigated',sync);
    window.addEventListener('pagehide',()=>{active?.dispose();active=null;});window.addEventListener('pageshow',sync);
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',sync,{once:true});else sync();
})();
