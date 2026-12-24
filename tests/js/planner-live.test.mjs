import test from 'node:test';
import assert from 'node:assert/strict';
import { plannerTaskState, groupPlannerTasks, compactPlannerTasks, plannerOverdueLabel, plannerDockSwipe } from '../../resources/js/pulse/planner-live.mjs';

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
