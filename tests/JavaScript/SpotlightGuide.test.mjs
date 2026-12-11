import test from 'node:test';
import assert from 'node:assert/strict';
import { openAcademyGuide, trisSpotlightGuide } from '../../resources/js/spotlight-guide.js';

test('a mounted guide acknowledges an explicit launch without navigation', () => {
    const target = new EventTarget();
    target.Event = Event;
    target.addEventListener('open-tris-guide', event => event.preventDefault());
    assert.equal(openAcademyGuide(target, {querySelector(){throw new Error('unexpected fallback');}}), true);
});

test('manual launch before initialization preserves intent and navigates to home', () => {
    const target = new EventTarget();
    target.Event = Event;
    let key, value, url;
    target.sessionStorage = {setItem(k,v){key=k;value=JSON.parse(v);}};
    target.location = {assign(v){url=v;}};
    assert.equal(openAcademyGuide(target,{querySelector(){return {dataset:{guideEntryKey:'user-guide',guideHome:'/home'}};}}),true);
    assert.equal(key,'user-guide');
    assert.ok(value.stamp > 0);
    assert.equal(url,'/home');
});

test('missing guide target never blocks the lesson permanently', () => {
    globalThis.window = {matchMedia:()=>({matches:false}), innerWidth:360, innerHeight:720};
    try {
        const guide = trisSpotlightGuide({mandatory:true});
        guide.open = true;
        guide.showWithoutTarget();
        assert.equal(guide.ready,true);
        assert.equal(guide.highlightStyle,'display:none');
        assert.equal(guide.panes[0].height,720);
    } finally {delete globalThis.window;}
});
