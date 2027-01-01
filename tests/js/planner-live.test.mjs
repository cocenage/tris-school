import test from 'node:test';
import assert from 'node:assert/strict';
import { plannerTaskState, groupPlannerTasks, compactPlannerTasks, plannerOverdueLabel, plannerDockSwipe, plannerTaskTitle, plannerTaskContext, plannerDateHeader, plannerTaskIconTone } from '../../resources/js/pulse/planner-live.mjs';

import { plannerSwipeTarget, plannerTimelineProgress, plannerWeekSwipe, plannerCalendarLabels, plannerWeekPage, plannerDockAxis, plannerVerticalOwner, plannerDateMorph } from '../../resources/js/pulse/planner-gesture.mjs';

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
    assert.equal(plannerDockSwipe({dx:0,dy:-160,month:false}),'week');
    assert.equal(plannerDockSwipe({dx:0,dy:80,month:true}),'week');
    assert.equal(plannerDockSwipe({dx:0,dy:80,month:false}),'home');
    assert.equal(plannerDockSwipe({dx:80,dy:-50,month:false}),null);
});

test('expanded planner never claims a vertical gesture, including both scroll edges', () => {
    for (const atTop of [true,false]) for (const atBottom of [true,false]) for (const direction of ['up','down']) {
        for (const calendar of [true,false]) for (const week of [true,false]) {
            assert.equal(plannerSwipeTarget({expanded:true,atTop,atBottom,calendar,week,direction,distance:direction==='up'?-160:160}),null);
        }
    }
    assert.equal(plannerSwipeTarget({expanded:false,direction:'up',distance:-80}),'tasks');
    assert.equal(plannerSwipeTarget({expanded:false,direction:'up',distance:-15}),null);
    assert.equal(plannerSwipeTarget({expanded:false,direction:'down',distance:80}),null);
});
test('task labels keep important meaning but omit secondary context from the row', () => {
    assert.equal(plannerTaskTitle({kind:'general',title:'Купить воду',type_label:'Задача',subtitle:'Личное'}),'Купить воду');
    assert.equal(plannerTaskContext({kind:'general',title:'Купить воду',subtitle:'Личное',partners:['Анна']}),'Личное · Вместе с: Анна');
    assert.equal(plannerTaskTitle({kind:'control',title:'Villa Luna',type_label:'Контроль'}),'Контроль · Villa Luna');
    assert.equal(plannerTaskTitle({kind:'coaching',title:'Коучинг с Анной',type_label:'Коучинг'}),'Коучинг с Анной');
    assert.equal(plannerTaskTitle({kind:'shift_plan',title:'График дежурств',subtitle:'На завтра'}),'График дежурств на завтра');
    assert.equal(plannerTaskTitle({kind:'shift_close',title:'Итоги дня',subtitle:'За вчера'}),'Итоги дня за вчера');
    assert.equal(plannerTaskTitle({kind:'shift_close',title:'Итоги дня',subtitle:'За вчера',archived:true,daily_state:'expired'}),'Итоги дня за вчера · Пропущено по сроку');
});
test('weekday labels fade at separate fixed positions and header typography uses staged opacity', () => {
    assert.deepEqual(plannerCalendarLabels(0),{week:0,month:0,largeDate:1,compactDate:0,neighbors:0});
    assert.deepEqual(plannerCalendarLabels(1),{week:1,month:0,largeDate:0,compactDate:0,neighbors:1});
    assert.deepEqual(plannerCalendarLabels(2),{week:0,month:1,largeDate:0,compactDate:1,neighbors:1});
    for (let i=0;i<=200;i++) {
        const {week,month,largeDate,compactDate}=plannerCalendarLabels(i/100);
        assert.ok(week===0 || month===0);
        assert.ok(largeDate===0 || compactDate===0);
    }
});

test('one continuous drag advances one calendar level and never skips the week', () => {
    assert.equal(plannerTimelineProgress(0,0),0);
    assert.equal(plannerTimelineProgress(0,-47),0.5);
    assert.equal(plannerTimelineProgress(0,-94),1);
    assert.equal(plannerTimelineProgress(0,-300),1);
    assert.equal(plannerTimelineProgress(1,-84),1.5);
    assert.equal(plannerTimelineProgress(1,-300),2);
    assert.equal(plannerTimelineProgress(2,84),1.5);
    assert.equal(plannerTimelineProgress(2,300),1);
    assert.equal(plannerTimelineProgress(1,47),.5);
    assert.equal(plannerTimelineProgress(1,300),0);
});
test('date glyph morph reaches the actual source and destination and brings neighbors in late',()=>{
    const source={x:33,y:80,size:72,weight:700,spacing:-4,line:1};
    const target={x:260,y:85,size:20,weight:600,spacing:-.6,line:1.15};
    const at0=plannerDateMorph(source,target,0),at1=plannerDateMorph(source,target,1);
    for(const k of Object.keys(source)){assert.ok(Math.abs(at0[k]-source[k])<.00001);assert.ok(Math.abs(at1[k]-target[k])<.00001);}
    const mid=plannerDateMorph(source,target,.5);
    assert.ok(mid.x>source.x&&mid.x<target.x);
    assert.ok(mid.size>target.size&&mid.size<source.size);
    assert.equal(plannerCalendarLabels(.7).neighbors,0);
    assert.equal(plannerCalendarLabels(1).neighbors,1);
    assert.ok(plannerDateMorph(source,target,.75).x>source.x+(target.x-source.x)*.9);
});
test('a second short swipe expands the week and a downward swipe collapses it', () => {
    assert.equal(plannerDockSwipe({dx:0,dy:-70,month:false,week:true}),'calendar');
    assert.equal(plannerDockSwipe({dx:0,dy:70,month:false,week:true}),'hide-week');
    const base={expanded:true,header:true,atTop:true,week:true,direction:'up',distance:-75};
    assert.equal(plannerSwipeTarget(base),null);
    assert.equal(plannerSwipeTarget({...base,direction:'down',distance:75}),null);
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
    for (const kind of ['shift_plan','inventory','cleaning','coaching','antigoccia','onboarding','control_recommendations']) {
        assert.equal(plannerTaskIconTone(kind),null,kind);
    }
    assert.equal(plannerTaskIconTone('tea'),'amber');
    assert.equal(plannerTaskIconTone('shift_close'),'violet');
});

test('date-only deadlines stay open through the selected day', () => {
    const item = task(1, {deadline_at:'2026-12-24T23:59:59+01:00', deadline_has_time:false});
    assert.equal(plannerTaskState(item, now), 'untimed');
    assert.equal(plannerTaskState(item, Date.parse('2026-12-25T00:00:00+01:00')), 'overdue');
});
test('a timed deadline can be overdue on the same day', () => {
    const item = task(2, {deadline_at:'2026-12-24T10:00:00+01:00', deadline_has_time:true});
    assert.equal(plannerTaskState(item, now), 'overdue');
});

test('planned work stays separate from a date-only deadline', () => {
    const item = task(90, {
        starts_at:'2026-12-24T10:00:00+01:00',
        deadline_at:'2026-12-24T23:59:59+01:00',
        deadline_has_time:false,
        duration_minutes:30,
    });
    assert.equal(plannerTaskState(item, Date.parse('2026-12-24T09:00:00+01:00')), 'upcoming');
    assert.equal(plannerTaskState(item, Date.parse('2026-12-24T10:15:00+01:00')), 'active');
    assert.equal(plannerTaskState(item, now), 'untimed');
    assert.equal(plannerTaskState(item, Date.parse('2026-12-24T23:59:59+01:00')), 'untimed');
    assert.equal(plannerTaskState(item, Date.parse('2026-12-25T00:00:00+01:00')), 'overdue');
});
test('an unfinished planned block does not expire before its independent deadline', () => {
    const item = task(91, {
        starts_at:'2026-12-24T09:00:00+01:00',
        deadline_at:'2026-12-25T12:00:00+01:00',
        duration_minutes:45,
    });
    assert.equal(plannerTaskState(item, now), 'untimed');
    assert.equal(plannerTaskState(item, Date.parse('2026-12-25T12:01:00+01:00')), 'overdue');
});

test('request workflow titles do not repeat the category', () => {
    assert.equal(plannerTaskTitle({kind:'request_workflow',title:'Рассмотреть заявку на выходной',type_label:'Заявка'}),'Рассмотреть заявку на выходной');
    assert.equal(plannerTaskTitle({kind:'request_workflow',title:'Ответить на обращение',type_label:'Обращение'}),'Ответить на обращение');
});


test('week pages use Monday to Sunday across month boundaries and restore today', () => {
    const today='2027-01-01';
    assert.deepEqual(plannerWeekPage(today,today),{start:'2026-12-28',target:today});
    assert.deepEqual(plannerWeekPage(today,today,1),{start:'2027-01-04',target:'2027-01-04'});
    assert.deepEqual(plannerWeekPage(today,today,-1),{start:'2026-12-21',target:'2026-12-27'});
    assert.deepEqual(plannerWeekPage('2027-01-04',today,-1),{start:'2026-12-28',target:today});
    assert.deepEqual(plannerWeekPage('2026-12-27',today,1),{start:'2026-12-28',target:today});
    assert.deepEqual(plannerWeekPage('2027-03-28',today,1),{start:'2027-03-29',target:'2027-03-29'});
});
test('bottom navigation distinguishes taps, horizontal drags and swipes from either side', () => {
    for(const sign of [-1,1]){
        assert.equal(plannerDockAxis(sign*3,3),null);
        assert.equal(plannerDockAxis(sign*8,-80),'y');
        assert.equal(plannerDockAxis(sign*80,8),'x');
        assert.equal(plannerDockAxis(sign*8,-80,'x'),'x');
        assert.equal(plannerDockSwipe({dx:sign*8,dy:80,month:true,week:true}),'week');
    }
    assert.equal(plannerDockAxis(20,20),null);
    assert.equal(plannerVerticalOwner({open:true,header:false,atTop:true,dy:80}),null);
});
