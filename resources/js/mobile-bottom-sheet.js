// Native dialog lifecycle. Independent of Alpine and Livewire initialization.
export function installMobileBottomSheets(root = document) {
    const states = new WeakMap();
    const selector = 'dialog.tris-mobile-bottom-sheet';
    const stateFor = sheet => {
        if (!states.has(sheet)) states.set(sheet, { drag: null, timer: null });
        return states.get(sheet);
    };
    const sync = sheet => {
        const id = sheet.id;
        root.querySelectorAll('[data-sheet-open]').forEach(button => {
            if (button.dataset.sheetOpen === id) button.setAttribute('aria-expanded', String(sheet.open));
        });
    };
    const reset = sheet => {
        const state = stateFor(sheet);
        clearTimeout(state.timer);
        state.timer = null;
        state.drag = null;
        delete sheet.dataset.state;
        delete sheet.dataset.sheetEntered;
        sheet.style.removeProperty('--sheet-offset');
        sheet.style.removeProperty('--sheet-backdrop-opacity');
        sync(sheet);
    };
    const open = sheet => {
        if (!sheet || !sheet.matches(selector) || sheet.open) return;
        reset(sheet);
        sheet.showModal();
        sync(sheet);
    };
    const close = sheet => {
        if (!sheet.open || sheet.dataset.state === 'closing') return;
        const state = stateFor(sheet);
        if (!sheet.dispatchEvent(new Event('tris-sheet-before-close', { cancelable: true }))) {
            state.drag = null;
            delete sheet.dataset.state;
            sheet.style.removeProperty('--sheet-offset');
            sheet.style.removeProperty('--sheet-backdrop-opacity');
            return;
        }
        state.drag = null;
        sheet.dataset.state = 'closing';
        const finish = () => {
            if (sheet.open) sheet.close();
            reset(sheet);
        };
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) finish();
        else state.timer = setTimeout(finish, 280);
    };

    let suppressClickUntil = 0;
    root.addEventListener('click', event => {
        if(performance.now() < suppressClickUntil && event.target.closest?.(selector)){
            event.preventDefault(); event.stopImmediatePropagation(); return;
        }
        const trigger = event.target.closest?.('[data-sheet-open]');
        if (trigger) {
            const sheet = root.getElementById(trigger.dataset.sheetOpen);
            if (sheet?.matches(selector)) {
                event.preventDefault();
                event.stopPropagation();
                open(sheet);
            }
            return;
        }
        const closeButton = event.target.closest?.('[data-sheet-close]');
        const sheet = closeButton?.closest(selector) || (event.target.matches?.(selector) ? event.target : null);
        if (sheet) {
            event.preventDefault();
            event.stopPropagation();
            close(sheet);
        }
    }, true);
    root.addEventListener('tris-sheet-open', event => {
        if (event.target.matches?.(selector)) open(event.target);
    }, true);
    root.addEventListener('animationend', event => {
        if (event.target.matches?.(selector) && event.animationName === 'tris-sheet-enter') {
            event.target.dataset.sheetEntered = 'true';
        }
    });
    root.addEventListener('cancel', event => {
        if (!event.target.matches?.(selector)) return;
        event.preventDefault();
        close(event.target);
    }, true);
    root.addEventListener('close', event => {
        if (event.target.matches?.(selector)) reset(event.target);
    }, true);
    // Touch events arbitrate between native content scrolling and pulling the sheet.
    // Start a drag anywhere when the inner scrolling region is at its upper edge.
    // A tap still reaches its original button/link when no drag was recognized.
    const devSheet = sheet => !!sheet?.closest('.tris-app-shell');
    const interactive = 'input,textarea,select,[contenteditable], [role=slider]';
    const scrollRegion = (target, sheet) => {
        for(let node=target; node && node!==sheet; node=node.parentElement){
            if(node.scrollHeight>node.clientHeight+2 && /auto|scroll/.test(getComputedStyle(node).overflowY)) return node;
        }
        return null;
    };
    // Long article contents and search results use native scrolling in their
    // body. The sheet can still be pulled by its header/handle.
    const nativeScroll = (target, sheet) => sheet.hasAttribute('data-sheet-native-scroll')
        && !!target.closest?.('[data-sheet-scroll]') && !!scrollRegion(target, sheet);
    let touchSheet = null;
    const begin = (sheet,target,x,y,id) => {
        const state=stateFor(sheet);
        state.drag={id,x,y,originY:y,time:performance.now(),sampleY:y,sampleAt:performance.now(),velocity:0,offset:0,active:false,scroll:scrollRegion(target,sheet)};
    };
    const move = (sheet,x,y,event) => {
        const drag=stateFor(sheet).drag;
        if(!drag)return;
        if(!drag.active){
            const dy=y-drag.originY,dx=x-drag.x;
            if(Math.abs(dx)>12 && Math.abs(dx)>Math.abs(dy)){stateFor(sheet).drag=null;return;}
            if(drag.scroll && drag.scroll.scrollTop>1){drag.y=y;return;}
            if(y-drag.y<=6 || Math.abs(dx)>Math.abs(dy))return;
            if(!event.cancelable){stateFor(sheet).drag=null;return;}
            drag.active=true;
            sheet.dataset.sheetEntered='true';
            sheet.dataset.state='dragging';
        }
        if(event.cancelable)event.preventDefault();
        const now=performance.now(),dt=now-drag.sampleAt;
        if(dt>8){drag.velocity=(y-drag.sampleY)/dt;drag.sampleY=y;drag.sampleAt=now;}
        drag.offset=Math.max(0,y-drag.y);
        sheet.style.setProperty('--sheet-offset',drag.offset+'px');
        sheet.style.setProperty('--sheet-backdrop-opacity',String(Math.max(.12,1-drag.offset/Math.max(1,sheet.offsetHeight))));
    };
    const finish = (sheet,cancelled) => {
        const state=stateFor(sheet),drag=state.drag;
        state.drag=null;
        if(!drag?.active)return;
        suppressClickUntil=performance.now()+350;
        const velocity=performance.now()-drag.sampleAt<110?drag.velocity:0;
        if(!cancelled && (drag.offset>Math.min(110,sheet.offsetHeight*.25) || (drag.offset>30 && velocity>.45)))close(sheet);
        else{
            delete sheet.dataset.state;
            sheet.style.removeProperty('--sheet-offset');
            sheet.style.removeProperty('--sheet-backdrop-opacity');
        }
    };
    root.addEventListener('touchstart',event=>{
        touchSheet=null;
        const sheet=event.target.closest?.(selector);
        if(!devSheet(sheet)||!sheet.open||sheet.dataset.state==='closing'||event.touches.length!==1||event.target.closest?.(interactive))return;
        if(nativeScroll(event.target,sheet))return;
        // The native dialog also receives backdrop events; do not start from outside its rectangle.
        const t=event.touches[0],bounds=sheet.getBoundingClientRect();
        if(t.clientY<bounds.top||t.clientY>bounds.bottom||t.clientX<bounds.left||t.clientX>bounds.right)return;
        touchSheet=sheet;begin(sheet,event.target,t.clientX,t.clientY,t.identifier);
    },{passive:true});
    root.addEventListener('touchmove',event=>{
        if(!touchSheet)return;
        if(event.touches.length!==1){finish(touchSheet,true);touchSheet=null;return;}
        const t=event.touches[0],d=stateFor(touchSheet).drag;
        if(d&&t.identifier===d.id)move(touchSheet,t.clientX,t.clientY,event);
    },{passive:false});
    root.addEventListener('touchend',event=>{
        if(!touchSheet)return;
        if(stateFor(touchSheet).drag?.active&&event.cancelable)event.preventDefault();
        finish(touchSheet,false);touchSheet=null;
    },{passive:false});
    root.addEventListener('touchcancel',()=>{if(touchSheet)finish(touchSheet,true);touchSheet=null;});
    root.addEventListener('pointerdown', event => {
        const handle=event.target.closest?.('[data-sheet-handle]');
        const sheet=event.target.closest?.(selector);
        if(!sheet?.open||sheet.dataset.state==='closing'||!event.isPrimary||event.button!==0)return;
        if(nativeScroll(event.target,sheet))return;
        if(devSheet(sheet)){
            if(event.pointerType==='touch'||event.target.closest?.(interactive))return;
        }else if(!handle)return;
        begin(sheet,event.target,event.clientX,event.clientY,event.pointerId);
        // Pointer capture is deferred until movement, so a click can still activate its link.
    });
    root.addEventListener('pointermove',event=>{
        const sheet=event.target.closest?.(selector);
        if(!sheet||(devSheet(sheet)&&event.pointerType==='touch'))return;
        const drag=stateFor(sheet).drag;
        if(!drag||drag.id!==event.pointerId)return;
        move(sheet,event.clientX,event.clientY,event);
        if(drag.active&&!sheet.hasPointerCapture(event.pointerId))sheet.setPointerCapture(event.pointerId);
    },{passive:false});
    const endPointer=(event,cancelled)=>{
        const sheet=event.target.closest?.(selector);
        if(!sheet||(devSheet(sheet)&&event.pointerType==='touch'))return;
        if(stateFor(sheet).drag?.id===event.pointerId)finish(sheet,cancelled);
    };
    root.addEventListener('pointerup',event=>endPointer(event,false));
    root.addEventListener('pointercancel',event=>endPointer(event,true));
    root.addEventListener('lostpointercapture',event=>endPointer(event,true));
    root.addEventListener('livewire:navigating', () => {
        root.querySelectorAll(selector + '[open]').forEach(sheet => {
            sheet.close();
            reset(sheet);
        });
    });
}
