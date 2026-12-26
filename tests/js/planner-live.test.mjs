import test from 'node:test';
import assert from 'node:assert/strict';
import { plannerTaskState, groupPlannerTasks, compactPlannerTasks, plannerOverdueLabel, plannerDockSwipe, plannerDateHeader, plannerTaskIconTone } from '../../resources/js/pulse/planner-live.mjs';

import { plannerSwipeTarget, plannerTimelineProgress, plannerWeekSwipe } from '../../resources/js/pulse/planner-gesture.mjs';

const now = Date.parse('2026-12-24T11:00:00+01:00');
const task = (id, fields = {}) => ({id, ...fields});
const a = task('control', {starts_at:'2026-12-24T10:00:00+01:00', deadline_at:'2026-12-24T12:00:00+01:00'});
const b = task('tea', {starts_at:'2026-12-24T11:00:00+01:00'});
const c = task('next', {starts_at:'2026-12-24T13:00:00+01:00'});
const d = task('later', {starts_at:'2026-12-24T15:00:00+01:00'});
const old = task('old', {starts_at:'2026-12-23T09:00:00+01:00'});

test('overlapping tasks remain active until their own deadlines', () => {
    assert.equal(plannerTaskState(a,now),'active');
    assert.equal(plannerTaskState(b,now),'active');
    assert.equal(plannerTaskState(a,Date.parse('2026-12-24T12:00:00+01:00')),'overdue');
});
test('today is grouped and compact keeps only current and one next', () => {
    const groups = groupPlannerTasks([d,a,old,task('untimed'),c,b,task('done',{done:true}),task('skipped',{archived:true})],now);
    assert.deepEqual(groups.active.map(x=>x.id),['tea','control']);
    assert.deepEqual(groups.upcoming.map(x=>x.id),['next','later']);
    assert.deepEqual(groups.untimed.map(x=>x.id),['untimed']);
    assert.deepEqual(groups.overdue.map(x=>x.id),['old']);
    assert.deepEqual(compactPlannerTasks(groups).map(x=>x.id),['tea','control','next']);
    assert.equal(groups.closed.length,2);
});
test('daily forms keep their existing active window', () => {
    assert.equal(plannerTaskState(task('form',{kind:'shift_plan',daily_state:'active',overdue:true}),now),'active');
    assert.equal(plannerTaskState(task('form',{kind:'shift_plan',daily_state:'expired',archived:true}),now),'closed');
    assert.equal(plannerTaskState(task('notes',{kind:'control_recommendations'}),now),'active');
});
test('carried task keeps its original date and relative label', () => {
    assert.equal(plannerTaskState(old,now),'overdue');
    assert.equal(plannerOverdueLabel(old,now),'Вчера');
    assert.equal(plannerOverdueLabel(task('older',{deadline_at:'2026-12-21T18:00:00+01:00'}),now),'3 дн. назад');
});
test('dock tap, short and long swipe, back and horizontal gesture', () => {
    assert.equal(plannerDockSwipe({dx:0,dy:-12,month:false}),null);
    assert.equal(plannerDockSwipe({dx:0,dy:-70,month:false}),'week');
    assert.equal(plannerDockSwipe({dx:0,dy:-160,month:false}),'calendar');
    assert.equal(plannerDockSwipe({dx:0,dy:80,month:true}),'tasks');
    assert.equal(plannerDockSwipe({dx:0,dy:80,month:false}),'home');
    assert.equal(plannerDockSwipe({dx:80,dy:-50,month:false}),null);
});

test('expanded planner progresses from the fixed header and from the end of the task list', () => {
    const base={expanded:true,atTop:true,atBottom:false,header:false,direction:'up',distance:-75};
    assert.equal(plannerSwipeTarget(base),null, 'do not steal native scrolling');
    assert.equal(plannerSwipeTarget({...base,header:true}),'week');
    assert.equal(plannerSwipeTarget({...base,atBottom:true}),'week');
    assert.equal(plannerSwipeTarget({...base,atBottom:true,distance:-165}),'calendar');
    assert.equal(plannerSwipeTarget({...base,header:true,distance:-165}),'calendar');
    assert.equal(plannerSwipeTarget({...base,header:true,distance:-15}),null);
    assert.equal(plannerSwipeTarget({...base,header:true,calendar:true}),null);
});
test('downward gestures preserve native scrolling and step back out of calendar', () => {
    const base={expanded:true,header:false,atTop:false,direction:'down',distance:80};
    assert.equal(plannerSwipeTarget(base),null);
    assert.equal(plannerSwipeTarget({...base,atTop:true}),'home');
    assert.equal(plannerSwipeTarget({...base,atTop:true,calendar:true}),'tasks');
    assert.equal(plannerSwipeTarget({...base,atTop:true,calendar:true,fullMonth:true}),'month');
    assert.equal(plannerSwipeTarget({...base,expanded:false,direction:'up',distance:-80}),'tasks');
});

test('the calendar grid follows a short pull to week and a longer pull to month', () => {
    assert.equal(plannerTimelineProgress(0,0),0);
    assert.equal(plannerTimelineProgress(0,-36),0.5);
    assert.equal(plannerTimelineProgress(0,-72),1);
    assert.equal(plannerTimelineProgress(0,-152),1.5);
    assert.ok(plannerTimelineProgress(0,-140)>1 && plannerTimelineProgress(0,-140)<2);
    assert.equal(plannerTimelineProgress(0,-232),2);
    assert.equal(plannerTimelineProgress(0,-300),2);
    assert.equal(plannerTimelineProgress(2,120),1);
    assert.equal(plannerTimelineProgress(2,240),0);
    assert.equal(plannerTimelineProgress(1,-160),2);
});
test('a second short swipe expands the week and a downward swipe collapses it', () => {
    assert.equal(plannerDockSwipe({dx:0,dy:-70,month:false,week:true}),'calendar');
    assert.equal(plannerDockSwipe({dx:0,dy:70,month:false,week:true}),'hide-week');
    const base={expanded:true,header:true,atTop:true,week:true,direction:'up',distance:-75};
    assert.equal(plannerSwipeTarget(base),'calendar');
    assert.equal(plannerSwipeTarget({...base,direction:'down',distance:75}),'hide-week');
});

test('week paging accepts a deliberate drag or a fast flick, not a tap or vertical scroll', () => {
    const swipe=(dx,dy=0,elapsed=400,width=393)=>plannerWeekSwipe({dx,dy,elapsed,width});
    assert.equal(swipe(-100),1);
    assert.equal(swipe(100),-1);
    assert.equal(swipe(-26,0,45),1);
    assert.equal(swipe(26,0,45),-1);
    assert.equal(swipe(-26,0,400),0);
    assert.equal(swipe(8,0,10),0);
    assert.equal(swipe(-120,150,90),0);
    assert.equal(swipe(-65,0,400,240),1);
});

test('day header has a weekday and exact date, calendar heading has month and year only for another year', () => {
    const now=new Date('2026-12-26T12:00:00Z');
    assert.deepEqual(plannerDateHeader(now,now),{weekday:'суббота',day:'26 декабря',month:'декабрь',year:'2026',showYear:false});
    assert.equal(plannerDateHeader(new Date('2027-01-01T12:00:00Z'),now).showYear,true);
    assert.equal(plannerDateHeader(new Date('2026-01-01T12:00:00Z'),now).showYear,false);
});
test('only selected task categories receive an icon accent', () => {
    assert.equal(plannerTaskIconTone('general'),null);
    assert.equal(plannerTaskIconTone('control'),null);
    assert.equal(plannerTaskIconTone('shift_plan'),'amber');
    assert.equal(plannerTaskIconTone('shift_close'),'violet');
    assert.equal(plannerTaskIconTone('inventory'),'teal');
});
