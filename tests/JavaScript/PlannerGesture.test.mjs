import test from 'node:test';
import assert from 'node:assert/strict';
import {plannerSwipeTarget,plannerCalendarScope,plannerDateSwipe} from '../../resources/js/pulse/planner-gesture.mjs';
const base={expanded:false,header:true,atTop:true,direction:'up',distance:80};
const target=opts=>plannerSwipeTarget({...base,...opts});
test('up opens planner regardless of distance; no second upward action',()=>{
    assert.equal(target({}),'tasks');
    assert.equal(target({distance:250}),'tasks');
    assert.equal(target({expanded:true,distance:250}),null);
    assert.equal(target({distance:20}),null);
});
test('down closes planner or calendar only from header or top of scroll',()=>{
    assert.equal(target({expanded:true,direction:'down'}),'home');
    assert.equal(target({expanded:true,header:false,atTop:true,direction:'down'}),'home');
    assert.equal(target({expanded:true,header:false,atTop:false,direction:'down'}),null);
    assert.equal(target({direction:'down'}),null);
});
test('scope swipes remain role-aware and do not wrap',()=>{
    assert.equal(plannerCalendarScope({scope:'mine',dx:-60,canViewTeam:true}),'team');
    assert.equal(plannerCalendarScope({scope:'team',dx:60,canViewTeam:true}),'personal');
    assert.equal(plannerCalendarScope({scope:'team',dx:-60,canViewTeam:true}),null);
    assert.equal(plannerCalendarScope({scope:'mine',dx:-60,canViewTeam:false}),null);
});
test('horizontal date gestures step once, with direction and axis lock',()=>{
    assert.equal(plannerDateSwipe(-70,5),1);
    assert.equal(plannerDateSwipe(70,5),-1);
    assert.equal(plannerDateSwipe(40,5),0);
    assert.equal(plannerDateSwipe(70,80),0);
});
