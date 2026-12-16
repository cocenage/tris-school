import test from 'node:test';
import assert from 'node:assert/strict';
import { readPlannerEntry, calendarEntryAllowed, validPlannerDate } from '../../resources/js/pulse/planner-entry.mjs';

test('shift calendar links preserve the exact date and employee', () => {
    const entry=readPlannerEntry('?planner=calendar&employee=42&day=2026-12-17');
    assert.deepEqual(entry,{mode:'calendar',employee:42,day:'2026-12-17'});
    assert.equal(calendarEntryAllowed(entry,{can_view_team:true,calendar_people:[{id:42}]}),true);
    assert.equal(calendarEntryAllowed(entry,{can_view_team:false,calendar_people:[{id:42}]}),false);
    assert.equal(calendarEntryAllowed(entry,{can_view_team:true,calendar_people:[{id:43}]}),false);
});
test('own calendar and return to tasks do not depend on team permission',()=>{
    assert.equal(calendarEntryAllowed(readPlannerEntry('?planner=calendar'),{calendar:[]}),true);
    assert.deepEqual(readPlannerEntry('?planner=tasks&from_shift=2026-12-17'),{mode:'tasks',fromShift:'2026-12-17'});
});
test('reject invalid employee ids and impossible dates',()=>{
    assert.equal(readPlannerEntry('?planner=calendar&employee=-1'),null);
    assert.equal(validPlannerDate('2026-02-30'),null);
    assert.equal(validPlannerDate('1999-12-31'),null);
    assert.equal(validPlannerDate('2028-02-29'),'2028-02-29');
});
