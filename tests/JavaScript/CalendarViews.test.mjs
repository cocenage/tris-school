import test from 'node:test';
import assert from 'node:assert/strict';
import { calendarEventVisible, calendarScheduleVisible, hourMinutes, placeScheduleItems } from '../../resources/js/pulse/calendar-views.mjs';

const layers={tasks:true,personalWeek:true,schedule:true,employeeSchedule:true,work:true,team:true};
const events=[
    {id:'personal-task-1:2027-01-11',type:'tasks'},
    {id:'admin-task-2',type:'tasks'},
    {id:'personal-work-1-2027-01-11',type:'personal_work'},
    {id:'holiday-1',type:'holiday'},
    {id:'workflow-1',type:'workflow'},
    {id:'absence-1',type:'vacation'},
];
test('personal and company contexts never mix calendar content',()=>{
    const visible=(context,scope)=>events.filter(e=>calendarEventVisible(e,context,scope,layers)).map(e=>e.id);
    assert.deepEqual(visible('personal','mine'),[events[0].id,events[2].id,events[5].id]);
    assert.deepEqual(visible('company','mine'),[events[3].id,events[4].id]);
    assert.deepEqual(visible('company','employee'),[events[3].id,events[4].id,events[5].id]);
    assert.deepEqual(visible('personal','employee'),[]);
});
test('company overlay contains only team absences and is never visible in personal calendar',()=>{
    assert.deepEqual(events.filter(e=>calendarEventVisible(e,'company','mine',layers,true)).map(e=>e.id),[events[5].id]);
    assert.equal(calendarEventVisible(events[5],'personal','mine',layers,true),false);
    assert.equal(calendarEventVisible(events[5],'company','mine',{...layers,team:false},true),false);
    assert.equal(calendarScheduleVisible('company','mine',layers),false);
    assert.equal(calendarScheduleVisible('company','employee',layers),true);
    assert.equal(calendarScheduleVisible('personal','mine',layers),true);
    assert.equal(calendarScheduleVisible('company','employee',{...layers,schedule:false}),true);
    assert.equal(calendarScheduleVisible('personal','mine',{...layers,employeeSchedule:false}),true);
    assert.equal(calendarEventVisible(events[2],'personal','mine',{...layers,personalWeek:false}),false);
});
test('hour layout separates all-day items and concurrent tasks without hiding work intervals',()=>{
    const {untimed,timed}=placeScheduleItems([
        {id:'work',type:'personal_work',time_start:'09:00',time_end:'17:00'},
        {id:'a',type:'tasks',time_start:'10:00',time_end:'11:00'},
        {id:'b',type:'tasks',time_start:'10:15'},
        {id:'c',type:'tasks',time_start:'11:00'},
        {id:'d',type:'tasks',time_start:null},
    ]);
    assert.deepEqual(untimed.map(e=>e.id),['d']);
    assert.deepEqual(timed.map(e=>[e.id,e.startMinute,e.endMinute,e.columns??null]),[
        ['work',540,1020,null],['a',600,660,2],['b',615,615,2],['c',660,660,1]
    ]);
    assert.equal(hourMinutes('24:00'),null);
    assert.equal(hourMinutes('09:75'),null);
    assert.equal(hourMinutes('00:00'),0);
});
