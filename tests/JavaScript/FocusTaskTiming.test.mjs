import { test } from 'node:test';
import assert from 'node:assert/strict';
import { activeTaskId, isTaskOverdue, latestStartedSlot, isTaskBehindSchedule } from '../../resources/js/pulse/task-timing.js';

const at = value => Date.parse(value);
const task = (id, start, deadline, done = false) => ({ id, starts_at: start, deadline_at: deadline, done });
const morning = task(1, '2026-12-07T13:17:00+01:00', '2026-12-07T23:59:00+01:00');
const later = task(2, '2026-12-07T16:00:00+01:00', '2026-12-07T18:00:00+01:00');

test('later slot replaces earlier slot and completion does not reactivate it', () => {
    const now = at('2026-12-07T17:00:00+01:00');
    assert.equal(activeTaskId([morning,later],now),2);
    assert.equal(activeTaskId([morning,{...later,done:true}],now),null);
    assert.equal(activeTaskId([morning,later],at('2026-12-07T19:00:00+01:00')),null);
});
test('ignore yesterday, future slots and untimed system tasks', () => {
    const now = at('2026-12-07T12:00:00+01:00');
    const yesterday = task(3,'2026-12-06T09:00:00+01:00','2026-12-07T23:59:00+01:00');
    assert.equal(activeTaskId([morning,later,yesterday,{id:'shift-plan'}],now),null);
});
test('deadlines and timezone offsets are compared as instants, completed tasks never overdue', () => {
    const now = at('2026-12-07T17:00:00+01:00');
    const due = task(3,'2026-12-07T14:00:00Z','2026-12-07T16:00:00Z');
    assert.equal(isTaskOverdue(due,now),true);
    assert.equal(isTaskOverdue({...due,done:true},now),false);
    assert.equal(activeTaskId([morning,due],now),null);
    assert.equal(activeTaskId([morning,later],at('2026-12-07T15:00:00Z')),2);
});
test('simultaneous slots prefer a still actionable task', () => {
    assert.equal(activeTaskId([{...later,done:true},{...later,id:4}],at('2026-12-07T17:00:00+01:00')),4);
});

test('unfinished earlier slots turn red even before their hard deadline', () => {
    const now = at('2026-12-07T17:00:00+01:00');
    const future = task(5,'2026-12-07T19:00:00+01:00','2026-12-07T21:00:00+01:00');
    const slot = latestStartedSlot([morning,later,future],now);
    assert.equal(isTaskOverdue(morning,now),false);
    assert.equal(isTaskBehindSchedule(morning,now,slot),true);
    assert.equal(isTaskBehindSchedule(later,now,slot),false);
    assert.equal(isTaskBehindSchedule(future,now,slot),false);
    assert.equal(isTaskBehindSchedule({...morning,done:true},now,slot),false);
    assert.equal(isTaskBehindSchedule({id:'shift-plan'},now,slot),false);
});
