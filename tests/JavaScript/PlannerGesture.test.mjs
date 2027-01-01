import test from 'node:test';
import assert from 'node:assert/strict';
import {plannerSwipeTarget,plannerCalendarScope,plannerDateSwipe,plannerVerticalOwner} from '../../resources/js/pulse/planner-gesture.mjs';
import {plannerDockSwipe} from '../../resources/js/pulse/planner-live.mjs';
const base={expanded:false,header:true,atTop:true,direction:'up',distance:80};
const target=opts=>plannerSwipeTarget({...base,...opts});
test('up opens planner regardless of distance; no second upward action',()=>{
    assert.equal(target({}),'tasks');
    assert.equal(target({distance:250}),'tasks');
    assert.equal(target({expanded:true,distance:250}),null);
    assert.equal(target({distance:20}),null);
});
test('expanded downward gestures belong to the panel at the top, and native scrolling elsewhere',()=>{
    // plannerSwipeTarget only handles opening the compact panel. The expanded
    // planner uses plannerVerticalOwner before its panel/dock commit path.
    assert.equal(target({expanded:true,direction:'down'}),null);
    assert.equal(target({direction:'down'}),null);
    assert.equal(plannerVerticalOwner({open:true,header:true,atTop:true,dy:80}),'panel');
    assert.equal(plannerVerticalOwner({open:true,header:false,atTop:true,dy:80}),'panel');
    assert.equal(plannerVerticalOwner({open:true,header:false,atTop:false,dy:80}),null);
    assert.equal(plannerVerticalOwner({open:true,header:true,atTop:true,dy:-80}),'timeline');
    assert.equal(plannerVerticalOwner({open:true,header:false,atTop:true,dy:-80}),null);
});
test('dock opens the timeline and can return from either calendar context without a scroll-top dependency',()=>{
    assert.equal(plannerDockSwipe({dx:0,dy:-80,month:false,week:false}),'week');
    assert.equal(plannerDockSwipe({dx:0,dy:-160,month:false,week:false}),'calendar');
    assert.equal(plannerDockSwipe({dx:0,dy:-80,month:false,week:true}),'calendar');
    assert.equal(plannerDockSwipe({dx:0,dy:80,month:true,week:true}),'tasks');
    assert.equal(plannerDockSwipe({dx:0,dy:80,month:false,week:true}),'hide-week');
    assert.equal(plannerDockSwipe({dx:0,dy:80,month:false,week:false}),'home');
    assert.equal(plannerDockSwipe({dx:0,dy:20,month:true,week:true}),null);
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
