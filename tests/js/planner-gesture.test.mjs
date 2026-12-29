import test from 'node:test';
import assert from 'node:assert/strict';
import { plannerVerticalOwner, plannerTimelineProgress } from '../../resources/js/pulse/planner-gesture.mjs';

test('compact planner opens on an upward drag', () => {
    assert.equal(plannerVerticalOwner({open:false,header:false,atTop:false,dy:-40}), 'panel');
    assert.equal(plannerVerticalOwner({open:false,header:true,atTop:true,dy:40}), null);
});
test('expanded header reveals the timeline and can close on a downward drag', () => {
    assert.equal(plannerVerticalOwner({open:true,header:true,atTop:true,dy:-40}), 'timeline');
    assert.equal(plannerVerticalOwner({open:true,header:true,atTop:true,dy:40}), 'panel');
    assert.ok(plannerTimelineProgress(0,-72)>=1);
    assert.ok(plannerTimelineProgress(0,-232)>=2);
});
test('expanded list keeps native scrolling away from the top', () => {
    assert.equal(plannerVerticalOwner({open:true,header:false,atTop:false,dy:40}), null);
    assert.equal(plannerVerticalOwner({open:true,header:false,atTop:false,dy:-40}), null);
});
