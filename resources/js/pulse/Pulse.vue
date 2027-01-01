<script setup>
import { computed, nextTick, onMounted, onBeforeUnmount, ref, watch } from 'vue';
import BirthdayConfetti from './BirthdayConfetti.vue';
import PlannerHours from './PlannerHours.vue';
import { calendarEventVisible, calendarScheduleVisible } from './calendar-views.mjs';
import RecommendationMediaPicker from '../focus-v2/RecommendationMediaPicker.vue';
import RecommendationTextField from '../focus-v2/RecommendationTextField.vue';
import { trisHaptics } from '../tris-haptics';
import { claimBirthday } from './birthday.js';
import { actionErrorMessage, networkActionError } from './action-errors.js';
import { plannerTaskState, groupPlannerTasks, compactPlannerTasks, plannerOverdueLabel, plannerDockSwipe, plannerTaskTitle, plannerTaskContext, plannerTaskIconTone, plannerDateHeader } from './planner-live.mjs';
import { readPlannerEntry, calendarEntryAllowed } from './planner-entry.mjs';
import { plannerSwipeTarget, plannerTimelineProgress, plannerWeekSwipe, plannerCalendarLabels, plannerVerticalOwner, plannerWeekPage, plannerDockAxis } from './planner-gesture.mjs';

const props = defineProps({ endpoint: { type: String, required: true }, focusMode: Boolean, preludeVisible: Boolean, greeting: {type:Array, default:()=>[]}, initialSnapshot: Object, rememberSnapshot: Function, avatar: String, journalEndpoint: String, iconTemplates: {type:Object, default:()=>({})} });
const snapshot = ref(props.initialSnapshot ?? null);
const plannerEntry = props.focusMode ? readPlannerEntry(location.search) : null;
let pendingCalendarEntry = plannerEntry?.mode === 'calendar' ? plannerEntry : null;
const returningShiftDate = ref(plannerEntry?.mode === 'tasks' ? plannerEntry.fromShift : null);
const phase = ref('loading');
const changed = ref(new Set());
const clock = ref(new Date());
let timer, controller, birthdayTimer, birthdayClock;
let disposed = false;
let refreshPending = false;
const panel = ref(null);
const frame = ref(null);
const entranceActive = ref(false);
let entrancePending = false;
const entranceAnimations = new Set();

function animateEntrance(element, delay = 0, duration = 420) {
    if (!element || typeof element.animate !== 'function') return;
    // Individual translate leaves the planner's existing swipe transforms intact.
    try {
        const animation = element.animate([
            { opacity: 0, translate: '0 12px' },
            { opacity: 1, translate: '0 0' },
        ], { duration, delay, easing: 'cubic-bezier(.16,1,.3,1)', fill: 'backwards' });
        entranceAnimations.add(animation);
        animation.finished.then(() => entranceAnimations.delete(animation), () => entranceAnimations.delete(animation));
        return animation;
    } catch { /* Opening motion is optional; the UI is already usable. */ }
}

function cancelEntrance() {
    entrancePending = false;
    entranceActive.value = false;
    for (const animation of entranceAnimations) animation.cancel();
    entranceAnimations.clear();
}

function beginEntrance() {
    if (plannerEntry || !props.focusMode || expanded.value || document.hidden
        || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
        || !frame.value?.animate) return;
    entrancePending = !snapshot.value;
    // The server-rendered date has already appeared with the same opening surface.
    if (!props.preludeVisible) animateEntrance(frame.value.querySelector('.tris-focus-shared-date'), 0, 420);
}

async function revealEntranceContent() {
    if (!entrancePending) return;
    entrancePending = false;
    entranceActive.value = true;
    await nextTick();
    if (disposed || !entranceActive.value || expanded.value || document.hidden) {
        cancelEntrance();
        return;
    }
    const root = frame.value;
    const animations = [
        ...(!props.greeting.length ? [animateEntrance(root?.querySelector('.tris-pulse-copy'), 65, 420)] : []),
        animateEntrance(root?.querySelector('.tris-focus-shift-assignment'), 125, 400),
        animateEntrance(root?.querySelector('.tris-focus-empty'), 125, 400),
    ];
    // Keep the already visible greeting in place; reveal only newly arrived facts.
    if (props.greeting.length) root?.querySelectorAll('[data-focus-fact]').forEach((part, index) => {
        animations.push(animateEntrance(part, 30 + Math.min(index, 5) * 25, 360));
    });
    // Cap the stagger so long task lists do not add seconds to opening.
    root?.querySelectorAll('.tris-focus-task-list .tris-focus-task').forEach((row, index) => {
        animations.push(animateEntrance(row, 145 + Math.min(index, 4) * 35, 360));
    });
    await Promise.allSettled(animations.filter(Boolean).map(animation => animation.finished));
    entranceActive.value = false;
}
const pulseSection = ref(null);
const pulseContent = ref(null);
const plannerScroll = ref(null);
const plannerContent = ref(null);
const scrollFade = ref({top:0,bottom:0});
function measureScrollFade() {
    const el=plannerScroll.value;
    if(!el)return;
    const max=Math.max(0,el.scrollHeight-el.clientHeight);
    const position=Math.min(max,Math.max(0,el.scrollTop));
    const top=Math.min(18,position),bottom=Math.min(28,max-position);
    if(scrollFade.value.top!==top||scrollFade.value.bottom!==bottom)scrollFade.value={top,bottom};
}
const restingTop = ref(null);
let focusResizeObserver;
function measureFocus() {
    if (!props.focusMode || !frame.value || !pulseSection.value || !pulseContent.value || expanded.value || dragTop.value!==null) return;
    const frameRect=frame.value.getBoundingClientRect();
    const dockRect=frame.value.closest('.tris-app-shell')?.querySelector('.tris-dock')?.getBoundingClientRect();
    const height=dockRect && dockRect.height>0 && dockRect.top>frameRect.top && dockRect.top<frameRect.bottom
        ? dockRect.top-frameRect.top : frame.value.clientHeight;
    if (!height) return;
    const styles=getComputedStyle(pulseSection.value);
    const needed=parseFloat(styles.paddingTop)+pulseContent.value.getBoundingClientRect().height+parseFloat(styles.paddingBottom)+10;
    // Keep the reference's resting proportions, but give longer real summaries room.
    const maxTop=Math.max(height*.56,height-225);
    restingTop.value=Math.round(Math.min(maxTop,Math.max(height*.56,needed)));
}
const restingPosition = computed(()=>restingTop.value ?? (frame.value?.clientHeight || 0)*.56);
const expanded = ref(plannerEntry?.mode === 'tasks');
const dragTop = ref(null);
const panelResizing = ref(false);
let panelResizeTimer;
watch(expanded,()=>{
    clearTimeout(panelResizeTimer);panelResizing.value=true;
    panelResizeTimer=setTimeout(()=>{panelResizing.value=false;},520);
},{flush:'sync'});
const scope = ref('mine');
const employee = ref(null);
const selectedDate = ref('');
const monthOpen = ref(false);
const calendarDisplay = ref('day');
const calendarContext = ref('personal');
const scheduleAnchor = ref(null);
const personalContext = computed(()=>calendarContext.value==='personal');
const calendarFiltersOpen = ref(false);
const calendarFilterSheet = ref(null);
const calendarPersonPickerOpen = ref(false);
const calendarPersonSearch = ref('');
function openCalendarFilters(){
    if(!monthOpen.value||!calendarFilterSheet.value)return;
    calendarFiltersOpen.value=true;
    calendarPersonPickerOpen.value=false;
    calendarPersonSearch.value='';
    calendarFilterSheet.value.dispatchEvent(new Event('tris-sheet-open',{bubbles:true}));
}
function closeCalendarFilters(){
    calendarFilterSheet.value?.close();
    calendarFiltersOpen.value=false;
    calendarPersonPickerOpen.value=false;
    calendarPersonSearch.value='';
}
function calendarFilterClosed(){
    calendarFiltersOpen.value=false;
    calendarPersonPickerOpen.value=false;
    calendarPersonSearch.value='';
}
const calendarLayers = ref({tasks:true,schedule:true,work:true,personalWeek:true,employeeSchedule:true,team:false});
const isFullMonth = computed(()=>monthOpen.value && calendarDisplay.value==='month');
const isHours = computed(()=>monthOpen.value&&personalContext.value&&calendarDisplay.value==='hours');
const scheduleVisible = computed(()=>calendarScheduleVisible(calendarContext.value,scope.value,calendarLayers.value));
const timelineDrag = ref(null);
const fullMonthDrag = ref(null);
const stableTimelineLevel = computed(()=>monthOpen.value?2:weekOpen.value?1:0);
const timelineLevel = computed(()=>timelineDrag.value ?? stableTimelineLevel.value);
const weekStripMode = computed(()=>timelineLevel.value<=1.001 && !isFullMonth.value);
const headerCompactProgress = computed(()=>expanded.value?clamp01(timelineLevel.value):0);
const calendarLabels = computed(()=>plannerCalendarLabels(timelineLevel.value));
const fullMonthProgress = computed(()=>fullMonthDrag.value ?? (timelineDrag.value!==null&&!isHours.value?clamp01(timelineLevel.value-1):isFullMonth.value?1:0));
const timelineMoving = computed(()=>timelineDrag.value!==null||fullMonthDrag.value!==null);
let timelineScrollOrigin=null;
function previewTimeline(level){
    if(timelineDrag.value===null){
        timelineScrollOrigin=plannerScroll.value?.scrollTop??0;
    }
    timelineDrag.value=level;
    if(plannerScroll.value && timelineScrollOrigin!==null){
        plannerScroll.value.scrollTop=timelineScrollOrigin*(1-clamp01(Math.abs(level-stableTimelineLevel.value)));
    }
}
function settleTimeline(restore=false){
    if(timelineScrollOrigin!==null&&plannerScroll.value)plannerScroll.value.scrollTop=restore?timelineScrollOrigin:0;
    timelineScrollOrigin=null;
    timelineDrag.value=null;fullMonthDrag.value=null;
}
const clamp01=value=>Math.max(0,Math.min(1,value));
function weekReveal(week){
    return week.days.some(cell=>cell.date===selected.value) ? clamp01(timelineLevel.value) : clamp01(timelineLevel.value-1);
}
function revealStyle(progress){return {gridTemplateRows:progress+'fr',opacity:progress};}
let calendarHandleDrag=null;
function setCalendarDisplay(value){
    if(value===calendarDisplay.value)return;
    if(value==='hours')scheduleAnchor.value=selected.value;
    calendarDisplay.value=value;
    closeCalendarFilters();
    if(plannerScroll.value)plannerScroll.value.scrollTop=0;
}
function toggleCalendarDisplay(){setCalendarDisplay(isFullMonth.value?'day':'month');}
function togglePersonalView(){setCalendarDisplay(isHours.value?'month':'hours');}
function setCalendarContext(value){
    if(value===calendarContext.value)return;
    calendarContext.value=value;
    setScope('mine');
    setCalendarDisplay('month');
    resetCalendarView();
    closeCalendarFilters();
    if(plannerScroll.value)plannerScroll.value.scrollTop=0;
}
function beginCalendarHandle(event){
    if(!event.isPrimary||event.button!==0)return;
    calendarHandleDrag={id:event.pointerId,y:event.clientY,from:isFullMonth.value?1:0};
    event.currentTarget.setPointerCapture?.(event.pointerId);
}
function moveCalendarHandle(event){
    if(calendarHandleDrag?.id!==event.pointerId)return;
    const dy=event.clientY-calendarHandleDrag.y;
    if(Math.abs(dy)>4||fullMonthDrag.value!==null)fullMonthDrag.value=clamp01(calendarHandleDrag.from+dy/150);
}
function endCalendarHandle(event,cancelled=false){
    if(calendarHandleDrag?.id!==event.pointerId)return;
    const dy=event.clientY-calendarHandleDrag.y;
    calendarHandleDrag=null;
    if(!cancelled&&Math.abs(dy)>=28){
        setCalendarDisplay(dy>0?'month':'day');
        skipClickUntil=performance.now()+350;
    }
    fullMonthDrag.value=null;
}
function selectCalendarDay(date){
    selectDate(date);
    setCalendarDisplay('day');
}
watch(monthOpen,open=>{if(open){calendarDisplay.value='month';}else{calendarDisplay.value='day';calendarContext.value='personal';closeCalendarFilters();}},{flush:'sync'});

const weekOpen = ref(false);
const calendarLevelSettling = ref(false);
let calendarLevelTimer;
watch(stableTimelineLevel,()=>{
    clearTimeout(calendarLevelTimer);
    calendarLevelSettling.value=true;
    calendarLevelTimer=setTimeout(()=>{calendarLevelSettling.value=false;},480);
},{flush:'sync'});
const overdueOpen = ref(false);
const lastPersonalEmployee = ref(null);
const statsPeriod = ref('month');
const statsFilter = ref(null);
const showPeople = ref(false);
const dayEditor = ref(null);
const dayReason = ref('');
const dayState = ref('');
const dayError = ref('');
const daySaving = ref(false);
const calendarPeople = computed(()=>snapshot.value?.focus?.calendar_people??[]);
const calendarPerson = computed(()=>calendarPeople.value.find(p=>p.id===employee.value));
const calendarOptions = computed(() => [
    {id:'__mine__', name:'Вся команда', thumbnail:null},
    ...calendarPeople.value.map(person => ({
        id: person.id, name: person.name, thumbnail: person.thumbnail || '',
        searchText: person.role === 'cleaner' ? 'Клинер' : 'Супервайзер',
    })),
]);
const calendarSelection = computed(() => scope.value === 'mine' ? '__mine__' : employee.value);
const selectedCalendarPersonName = computed(()=>scope.value==='mine'?'Вся команда':calendarPerson.value?.name||currentPlanner.value?.employee?.name||'Сотрудник');
const filteredCalendarPeople = computed(()=>{
    const term=calendarPersonSearch.value.trim().toLocaleLowerCase('ru');
    return calendarOptions.value.filter(person=>!term||person.name.toLocaleLowerCase('ru').includes(term));
});
function pickCalendar(id){
    if (id === '__mine__') { closeCalendarFilters();setScope('mine');setCalendarDisplay('month');resetCalendarView();return; }
    const person = calendarPeople.value.find(person => String(person.id) === String(id));
    if (person) {closeCalendarFilters();openCalendar('employee', person.id);}
}
function openPersonalCalendar(){
    openCalendar('mine');
}
const canEditSelectedDay = computed(()=>scope.value==='employee' && !!currentPlanner.value?.change_day_url && selected.value>=todayKey.value
    && ['planned_work','regular_day_off','no_work','approved_absence'].includes(selectedDay.value?.state) && !requestHistory.value.some(item=>item.type!=='manual_adjustment' && item.status==='approved' && !item.superseded) && !selectedDay.value?.pending);
function editDay(){
    if(!canEditSelectedDay.value)return;
    dayState.value=selectedDay.value.state==='planned_work'?'regular_day_off':'planned_work';
    dayReason.value='';dayError.value='';dayEditor.value?.dispatchEvent(new Event('tris-sheet-open',{bubbles:true}));
}
async function saveDay(){
    if(daySaving.value||!canEditSelectedDay.value||!dayReason.value.trim())return;
    daySaving.value=true;dayError.value='';
    try{
        const token=document.querySelector('meta[name="csrf-token"]')?.content;
        const url=destination({action:{type:'navigate',url:currentPlanner.value.change_day_url}});
        if(!token){dayError.value=actionErrorMessage(419,'Не удалось сохранить день.');return;}
        if(!url){dayError.value='Не удалось сохранить день.';return;}
        const response=await fetch(url,{method:'POST',credentials:'same-origin',redirect:'error',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':token},body:JSON.stringify({date:selected.value,state:dayState.value,reason:dayReason.value.trim()})});
        if(!response.ok){const data=await response.json().catch(()=>({}));dayError.value=actionErrorMessage(response.status,'Не удалось сохранить день.',data.errors);return;}
        calendarCache.value={};
        if(snapshot.value)snapshot.value={...snapshot.value,planner:null};
        dayEditor.value?.close();
        if(controller){refreshPending=true;controller.abort();}else await refresh();
    }catch{dayError.value=networkActionError(navigator.onLine,'Не удалось сохранить день. Попробуйте ещё раз.');}finally{daySaving.value=false;}
}
const showRegular = ref(false);
const expandedWeeks = ref({});
const openDayEvents = ref({});
const monthOffset=ref(0);
const monthViewport=ref(null);
const monthHeight=ref(null);
let monthPageHeights=null;
const monthSettling=ref(false);
const monthRecentering=ref(false);
const monthDuration=ref(360);
let monthSnapTimer;
const eventTone = event => event.type==='personal_work'?'personal':event.type==='strike'?'risk':event.type==='peak'?'attention':['holiday','vacation','day_off'].includes(event.type)?'personal':'work';
const teamEnabled = computed(()=>!personalContext.value && scope.value==='mine' && canViewTeam.value && calendarLayers.value.team);
const teamRequested = computed(()=>monthOpen.value && teamEnabled.value);
const teamCalendar = computed(()=>teamEnabled.value?(calendarProjection.value?.team_overlay?.calendar??[]):[]);
const teamSummary = computed(()=>teamEnabled.value?(currentPlanner.value?.team_overlay?.staff_summary??null):null);
const teamSelectedDay = computed(()=>teamCalendar.value.find(day=>day.date===selected.value));
const calendarLayerOptions = computed(()=>personalContext.value?[
    {key:'tasks',label:'Мои задачи'},
    {key:'personalWeek',label:'Моя рабочая неделя'},
    ...((calendarProjection.value?.calendar?.length||snapshot.value?.focus?.calendar?.length)?[{key:'schedule',label:'Мой график'}]:[]),
]:[
    {key:'work',label:'Рабочие события'},
    ...(scope.value==='employee'?[{key:'employeeSchedule',label:'График сотрудника'}]:[]),
]);
function includesCalendarEvent(event){
    return calendarEventVisible(event,calendarContext.value,scope.value,calendarLayers.value);
}
function includesTeamEvent(event){
    return teamEnabled.value&&calendarEventVisible(event,calendarContext.value,scope.value,calendarLayers.value,true);
}
function monthEventsFor(projection){return [
    ...[
        ...(projection?.month_events??[]),
        ...(scope.value==='mine'?(projection?.personal_month_tasks??[]):[]),
    ].filter(includesCalendarEvent),
    ...(projection?.team_overlay?.month_events??[]).filter(includesTeamEvent),
];}
const calendarMonthEvents = computed(()=>monthEventsFor(calendarProjection.value));
const calendarDayEvents = computed(()=>[
    ...(currentPlanner.value?.events??[]).filter(event=>event.type!=='tasks' && !['vacation','day_off'].includes(event.type) && includesCalendarEvent(event)),
    ...(currentPlanner.value?.team_overlay?.events??[]).filter(includesTeamEvent),
]);
function markersFor(cells,events,target,hasTasks=false){
    const result={};
    for(const cell of cells){
        const tones=new Set(events.filter(e=>e.start<=cell.date&&e.end>=cell.date)
            .map(e=>e.type==='tasks'?'task':eventTone(e)));
        if(personalContext.value&&scope.value==='mine'&&calendarLayers.value.tasks&&cell.date===target&&hasTasks)tones.add('task');
        result[cell.date]=[...tones];
    }
    return result;
}
const calendarMarkers = computed(()=>markersFor(dateCells.value,calendarMonthEvents.value,selected.value,!!currentPlanner.value?.tasks?.length));
function calendarWeeksFor(cells,events){
    const result=[];
    for(let i=0;i<cells.length;i+=7){
        const days=cells.slice(i,i+7), first=days[0].date,last=days[6].date, lanes=[];
        const matching=events.filter(e=>e.start<=last&&e.end>=first).sort((a,b)=>(b.priority??0)-(a.priority??0)||a.start.localeCompare(b.start)||a.id.localeCompare(b.id));
        for(const e of matching){
            const start=Math.max(0,days.findIndex(d=>d.date>=e.start)), end=e.end>=last?7:days.findIndex(d=>d.date>e.end);
            const item={...e,col:start+1,span:Math.max(1,end-start)};
            let lane=lanes.find(l=>l.every(x=>x.col+x.span<=item.col||item.col+item.span<=x.col));
            if(!lane){lane=[];lanes.push(lane);}
            lane.push(item);
        }
        result.push({key:first,days,lanes});
    }
    return result;
}
const weeks = computed(()=>calendarWeeksFor(dateCells.value,calendarMonthEvents.value));
function resetCalendarView(){expandedWeeks.value={};openDayEvents.value={};showPeople.value=false;showRegular.value=false;statsFilter.value=null;}
function openCalendar(value='mine',id=null){
    if(performance.now()<skipClickUntil)return;
    if(value!=='mine'&&!canViewTeam.value)return;
    const company=value==='team'||value==='employee';
    if(value==='team'){calendarLayers.value.team=true;value='mine';id=null;}
    if(value==='employee'&&id===null)return;
    expanded.value=true;monthOpen.value=true;weekOpen.value=true;
    calendarContext.value=company?'company':'personal';
    setCalendarDisplay('month');
    if(value!=='team')lastPersonalEmployee.value=value==='employee'?id:null;
    setScope(value,id);resetCalendarView();
}
function applyCalendarEntry(){
    if(!pendingCalendarEntry || !snapshot.value?.focus)return;
    const entry=pendingCalendarEntry;
    pendingCalendarEntry=null;
    if(!calendarEntryAllowed(entry,snapshot.value.focus))return;
    if(entry.day) selectedDate.value=entry.day;
    skipClickUntil=0;
    openCalendar(entry.employee===null?'mine':'employee',entry.employee);
    // Fetch the day projection even when the initial calendar state already matches.
    nextTick(()=>{if(!disposed&&!controller&&!currentPlanner.value)refresh();});
}function monthTap(){
    if(performance.now()<skipClickUntil)return;
    if(monthOpen.value){
        monthOpen.value=false;weekOpen.value=true;
        setScope('mine');resetCalendarView();
        return;
    }
    openCalendar('mine');
}
function adjacentMonth(target,direction){
    const value=parseDay(target);
    const d=value.getUTCDate();
    value.setUTCMonth(value.getUTCMonth()+direction,1);
    const max=new Date(Date.UTC(value.getUTCFullYear(),value.getUTCMonth()+1,0)).getUTCDate();
    value.setUTCDate(Math.min(d,max));
    const key=dateKey(value);
    return key>='2000-01-01'&&key<='2100-12-31'?key:null;
}
let monthGesture=null, monthSuppress=0;
const weekOffset=ref(0);
const weekSettling=ref(false);
const weekRecentering=ref(false);
const weekDuration=ref(360);
let weekGesture=null,weekSnapTimer;
const weekLabels=['Пн','Вт','Ср','Чт','Пт','Сб','Вс'];
const weekPages=computed(()=>[-1,0,1].map(offset=>{
    const {start,target}=plannerWeekPage(selected.value,todayKey.value,offset);
    const cells=Array.from({length:7},(_,i)=>{
        const date=shiftDay(start,i);
        return {date,day:Number(date.slice(-2)),label:weekLabels[i]};
    });
    return {offset,target,cells};
}));
function resetWeekGesture(){
    clearTimeout(weekSnapTimer);
    weekGesture=null;weekSettling.value=false;weekOffset.value=0;
}
function startWeekGesture(id,x,y,width){
    if(weekSettling.value||!weekOpen.value||monthOpen.value)return;
    monthSuppress=0;
    weekGesture={id,x,y,width:Math.max(1,width),started:performance.now(),axis:null};
}
function moveWeekGesture(id,x,y){
    const g=weekGesture;
    if(!g||g.id!==id)return false;
    const dx=x-g.x,dy=y-g.y;
    if(!g.axis&&Math.max(Math.abs(dx),Math.abs(dy))>5){
        if(Math.abs(dx)>Math.abs(dy)*1.2)g.axis='x';
        else if(Math.abs(dy)>Math.abs(dx)*1.2)g.axis='y';
    }
    if(g.axis!=='x')return false;
    weekOffset.value=Math.max(-g.width,Math.min(g.width,dx));
    return true;
}
function finishWeekPage(direction){
    if(direction){
        // No vertical row animation when changing the selected week: the
        // neighbor that just arrived becomes the central page instantly.
        weekRecentering.value=true;
        selectDate(plannerWeekPage(selected.value,todayKey.value,direction).target);
        nextTick(()=>requestAnimationFrame(()=>requestAnimationFrame(()=>{weekRecentering.value=false;})));
    }
    resetWeekGesture();
}
function settleWeek(direction,width){
    if(weekSettling.value)return;
    const target=direction?-direction*width:0;
    const distance=Math.abs(target-weekOffset.value);
    const reduced=window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    if(reduced||distance<1){
        finishWeekPage(direction);
        return;
    }
    weekDuration.value=Math.round(Math.max(260,Math.min(420,240+180*distance/Math.max(1,width))));
    weekSettling.value=true;
    weekOffset.value=target;
    monthSuppress=performance.now()+weekDuration.value+60;
    // The adjacent page is already on-screen. Replace it with the identical
    // central page in one Vue update, without animating that reset.
    weekSnapTimer=setTimeout(()=>finishWeekPage(direction),weekDuration.value);
}
function endWeekGesture(id,x,y,cancelled=false){
    const g=weekGesture;
    if(!g||g.id!==id)return false;
    weekGesture=null;
    const dx=x-g.x,dy=y-g.y;
    if(g.axis!=='x')return false;
    const direction=cancelled?0:plannerWeekSwipe({dx,dy,elapsed:performance.now()-g.started,width:g.width});
    monthSuppress=performance.now()+420;
    settleWeek(direction,g.width);
    return true;
}
function weekTouchStart(event){
    if(event.touches.length!==1){resetWeekGesture();return;}
    const t=event.touches[0];
    startWeekGesture('week:'+t.identifier,t.clientX,t.clientY,event.currentTarget.clientWidth);
}
function weekTouchMove(event){
    if(event.touches.length!==1){resetWeekGesture();return;}
    const t=event.touches[0];
    if(moveWeekGesture('week:'+t.identifier,t.clientX,t.clientY)&&event.cancelable)event.preventDefault();
}
function weekTouchEnd(event,cancelled=false){
    if(!weekGesture)return;
    const t=Array.from(event.changedTouches).find(t=>'week:'+t.identifier===weekGesture.id);
    if(!t){if(cancelled)resetWeekGesture();return;}
    if(endWeekGesture('week:'+t.identifier,t.clientX,t.clientY,cancelled)&&event.cancelable)event.preventDefault();
}
function weekPointerDown(event){
    if(event.pointerType==='touch'||!event.isPrimary||event.button!==0)return;
    startWeekGesture(event.pointerId,event.clientX,event.clientY,event.currentTarget.clientWidth);
}
function weekPointerMove(event){
    if(event.pointerType==='touch')return;
    if(moveWeekGesture(event.pointerId,event.clientX,event.clientY)){
        if(!event.currentTarget.hasPointerCapture?.(event.pointerId))event.currentTarget.setPointerCapture?.(event.pointerId);
        if(event.cancelable)event.preventDefault();
    }
}
function weekPointerUp(event,cancelled=false){
    if(event.pointerType==='touch')return;
    if(endWeekGesture(event.pointerId,event.clientX,event.clientY,cancelled)&&event.cancelable)event.preventDefault();
}
watch([monthOpen,weekOpen,expanded],()=>{if(monthOpen.value||!weekOpen.value||!expanded.value)resetWeekGesture();});

function resetMonthGesture(){
    clearTimeout(monthSnapTimer);
    monthGesture=null;monthSettling.value=false;monthOffset.value=0;
    monthHeight.value=null;monthPageHeights=null;
}
function readMonthPageHeights(){
    const viewport=monthViewport.value;
    if(!viewport)return null;
    const center=viewport.querySelector('[data-month-offset="0"]')?.offsetHeight;
    if(!center)return null;
    return {0:center,[-1]:viewport.querySelector('[data-month-offset="-1"]')?.offsetHeight??center,1:viewport.querySelector('[data-month-offset="1"]')?.offsetHeight??center};
}
function monthHeightFor(offset,width){
    if(!monthPageHeights)return null;
    const direction=offset<0?1:offset>0?-1:0;
    const progress=Math.min(1,Math.abs(offset)/Math.max(1,width));
    return monthPageHeights[0]+(monthPageHeights[direction]-monthPageHeights[0])*progress;
}
function startMonthGesture(id,x,y,width){
    if(monthSettling.value||!monthOpen.value||timelineMoving.value)return;
    monthSuppress=0;
    monthPageHeights=readMonthPageHeights();
    monthGesture={id,x,y,width:Math.max(1,width),started:performance.now(),axis:null};
}
function moveMonthGesture(id,x,y){
    const g=monthGesture;
    if(!g||g.id!==id)return false;
    const dx=x-g.x,dy=y-g.y;
    if(!g.axis&&Math.max(Math.abs(dx),Math.abs(dy))>5){
        if(Math.abs(dx)>Math.abs(dy)*1.2)g.axis='x';
        else if(Math.abs(dy)>Math.abs(dx)*1.2)g.axis='y';
    }
    if(g.axis!=='x')return false;
    const direction=dx<0?1:-1;
    const limit=adjacentMonth(selected.value,direction)?g.width:0;
    monthOffset.value=Math.max(-limit,Math.min(limit,dx));
    monthHeight.value=monthHeightFor(monthOffset.value,g.width);
    return true;
}
function finishMonthPage(direction){
    const target=direction?adjacentMonth(selected.value,direction):null;
    if(target){
        monthRecentering.value=true;
        selectDate(target);expandedWeeks.value={};
        nextTick(()=>requestAnimationFrame(()=>requestAnimationFrame(()=>{monthRecentering.value=false;})));
    }
    resetMonthGesture();
}
function settleMonth(direction,width){
    if(monthSettling.value)return;
    if(direction&&!adjacentMonth(selected.value,direction))direction=0;
    const target=direction?-direction*width:0;
    const distance=Math.abs(target-monthOffset.value);
    const reduced=window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    if(reduced||distance<1){finishMonthPage(direction);return;}
    monthDuration.value=Math.round(Math.max(260,Math.min(420,240+180*distance/Math.max(1,width))));
    monthSettling.value=true;
    monthPageHeights??=readMonthPageHeights();
    monthOffset.value=target;
    monthHeight.value=monthHeightFor(target,width);
    monthSuppress=performance.now()+monthDuration.value+60;
    monthSnapTimer=setTimeout(()=>finishMonthPage(direction),monthDuration.value);
}
function endMonthGesture(id,x,y,cancelled=false){
    const g=monthGesture;
    if(!g||g.id!==id)return false;
    monthGesture=null;
    if(g.axis!=='x')return false;
    const direction=cancelled?0:plannerWeekSwipe({dx:x-g.x,dy:y-g.y,elapsed:performance.now()-g.started,width:g.width});
    monthSuppress=performance.now()+420;
    settleMonth(direction,g.width);
    return true;
}
function monthTouchStart(event){
    if(!monthOpen.value)return;
    if(event.touches.length!==1){resetMonthGesture();return;}
    const t=event.touches[0];
    startMonthGesture('month:'+t.identifier,t.clientX,t.clientY,event.currentTarget.clientWidth);
}
function monthTouchMove(event){
    if(!monthGesture)return;
    if(event.touches.length!==1){resetMonthGesture();return;}
    const t=event.touches[0];
    if(moveMonthGesture('month:'+t.identifier,t.clientX,t.clientY)&&event.cancelable)event.preventDefault();
}
function monthTouchEnd(event,cancelled=false){
    if(!monthGesture)return;
    const t=Array.from(event.changedTouches).find(t=>'month:'+t.identifier===monthGesture.id);
    if(!t){if(cancelled)resetMonthGesture();return;}
    if(endMonthGesture('month:'+t.identifier,t.clientX,t.clientY,cancelled)&&event.cancelable)event.preventDefault();
}
function monthPointerDown(event){
    if(event.pointerType==='touch'||!event.isPrimary||event.button!==0)return;
    startMonthGesture(event.pointerId,event.clientX,event.clientY,event.currentTarget.clientWidth);
}
function monthPointerMove(event){
    if(event.pointerType==='touch')return;
    if(moveMonthGesture(event.pointerId,event.clientX,event.clientY)){
        if(!event.currentTarget.hasPointerCapture?.(event.pointerId))event.currentTarget.setPointerCapture?.(event.pointerId);
        if(event.cancelable)event.preventDefault();
    }
}
function monthPointerUp(event,cancelled=false){
    if(event.pointerType==='touch')return;
    if(endMonthGesture(event.pointerId,event.clientX,event.clientY,cancelled)&&event.cancelable)event.preventDefault();
}
watch([monthOpen,expanded,scope,employee],()=>{resetMonthGesture();});
function suppressMonthClick(e){if(performance.now()<monthSuppress){e.preventDefault();e.stopPropagation();}}
function selectEvent(event,week){selectCalendarDay(event.start<week.days[0].date?week.days[0].date:event.start);}
function dateRange(event){
    const start=new Intl.DateTimeFormat('ru-RU',{day:'numeric',month:'short',timeZone:'UTC'}).format(parseDay(event.start));
    const end=new Intl.DateTimeFormat('ru-RU',{day:'numeric',month:'short',timeZone:'UTC'}).format(parseDay(event.end));
    return event.start===event.end?'Весь день':start+' – '+end;
}
const todayKey = computed(() => snapshot.value?.date || new Intl.DateTimeFormat('sv-SE',{timeZone:'Europe/Rome'}).format(clock.value));
const selected = computed(() => selectedDate.value || todayKey.value);
const taskCreateUrl = computed(() => {
    const base = snapshot.value?.focus?.task_create_url;
    if (!base) return null;
    const url = new URL(base, location.href);
    url.searchParams.set('create', '1');
    url.searchParams.set('planner', '1');
    url.searchParams.set('date', selected.value);
    return url.pathname + url.search;
});
const parseDay = value => new Date(value+'T12:00:00Z');
const dateKey = value => value.toISOString().slice(0,10);
function shiftDay(value, count) {
    const day=parseDay(value);
    day.setUTCDate(day.getUTCDate()+count);
    return dateKey(day);
}
const currentPlanner = computed(() => {
    const plan=snapshot.value?.planner;
    // Keep today's tasks on the same data source while the panel opens.
    if (!monthOpen.value && scope.value==='mine' && selected.value===todayKey.value) return snapshot.value?.focus ?? null;
    if (plan?.date===selected.value && plan.scope===scope.value && (scope.value!=='employee'||plan.employee?.id===employee.value)) return plan;
    // Keep today's tasks in place during the calendar reveal; the additional
    // calendar data can arrive without replacing the list with a loading state.
    if (scope.value==='mine' && selected.value===todayKey.value) return snapshot.value?.focus ?? null;
    return null;
});
const calendarStatistics = computed(() => currentPlanner.value?.calendar_statistics ?? null);
const calendarStatItems = computed(() => {
    const counts = calendarStatistics.value?.counts ?? {};
    return [
        {key:'work_days',label:'Рабочие дни'},
        {key:'regular_days_off',label:'Выходные по графику'},
        {key:'additional_days_off',label:'Дополнительные выходные'},
        {key:'vacation_days',label:'Отпуск'},
        {key:'unpaid_leave_days',label:'Отгулы'},
        {key:'rejected_requests',label:'Отклонённые заявки'},
    ].map(item=>({...item,value:counts[item.key] ?? 0}));
});
const calendarStatsHistory = computed(() => (calendarStatistics.value?.history ?? [])
    .filter(item=>item.key===statsFilter.value));
function setStatsPeriod(period){
    if(!['month','quarter','year'].includes(period)||statsPeriod.value===period)return;
    statsPeriod.value=period;statsFilter.value=null;
}
const birthdayKey = computed(() => {
    const romeDate = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Rome' }).format(clock.value);
    return props.focusMode && snapshot.value?.date === romeDate
        ? snapshot.value?.focus?.birthday_key || null : null;
});
const displaySegments = computed(() => (snapshot.value?.segments ?? (props.focusMode && phase.value === 'loading' ? props.greeting : [])).map(segment =>
    birthdayKey.value && segment.id === 'greeting'
        ? { ...segment, text: snapshot.value.segments.some(s => s.id === 'name') ? 'С днём рождения, ' : 'С днём рождения!' }
        : segment));
const confettiVisible = ref(false);
watch([birthdayKey, expanded], ([key, isExpanded]) => {
    if (!key) {
        clearTimeout(birthdayTimer);
        confettiVisible.value = false;
        return;
    }
    if (isExpanded || document.hidden) return;
    let storage;
    try { storage = window.localStorage; } catch {}
    if (!claimBirthday(key, storage) || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) return;
    confettiVisible.value = true;
    clearTimeout(birthdayTimer);
    birthdayTimer = setTimeout(() => { confettiVisible.value = false; }, 4200);
}, { flush: 'post' });
const currentAvatar = computed(() => snapshot.value?.focus?.avatar || props.avatar || '');
const avatarInitial = computed(() => snapshot.value?.focus?.initials || displaySegments.value.find(s=>s.id==='name')?.text.trim().slice(0,1).toUpperCase() || '•');
watch(currentAvatar,()=>avatarFailed.value=false);
const canViewTeam = computed(() => !!snapshot.value?.focus?.can_view_team);
const selectedWeekday = computed(() => new Intl.DateTimeFormat('ru-RU',{weekday:'short',timeZone:'UTC'}).format(parseDay(selected.value)));
const selectedLabel = computed(() => new Intl.DateTimeFormat('ru-RU',{day:'numeric',month:'long',timeZone:'UTC'}).format(parseDay(selected.value)));
const selectedMonth = computed(() => new Intl.DateTimeFormat('ru-RU',{month:'long',year:'numeric',timeZone:'UTC'}).format(parseDay(selected.value)));
const calendarCache = ref({});
const calendarCacheKey = (kind,id,date) => kind+':'+(id??'')+':'+date.slice(0,7);
function projectionForMonth(target){
    const plan=snapshot.value?.planner;
    const matches=plan?.scope===scope.value && plan?.date?.slice(0,7)===target.slice(0,7)
        && (scope.value!=='employee'||plan.employee?.id===employee.value);
    if(matches) return plan;
    const cached=calendarCache.value[calendarCacheKey(scope.value,employee.value,target)];
    if(cached)return cached;
    if(scope.value==='mine' && todayKey.value.slice(0,7)===target.slice(0,7))return snapshot.value?.focus;
    return null;
}
const calendarProjection = computed(()=>projectionForMonth(selected.value));
const selectedCalendar = computed(() => calendarProjection.value?.calendar ?? []);
const selectedDay = computed(() => selectedCalendar.value.find(d=>d.date===selected.value));
const requestHistory = computed(() => scope.value==='team' ? [] : currentPlanner.value?.request_history ?? []);
const manualDayOff = computed(()=>selectedDay.value?.state==='regular_day_off' && requestHistory.value.some(item=>item.type==='manual_adjustment' && item.state==='regular_day_off' && !item.superseded));
const requestStatusLabels = {pending:'Ожидает решения',approved:'Одобрено',rejected:'Отклонено',cancelled:'Отменено',canceled:'Отменено'};
function requestStatus(item){return item.superseded?'Изменено':requestStatusLabels[item.status]||'Статус неизвестен';}
const plannerTasks = computed(() => currentPlanner.value?.tasks ?? []);
function buildDateCells(month,target=selected.value,projection=calendarProjection.value){
    const value=parseDay(target);
    if(month) value.setUTCDate(1);
    value.setUTCDate(value.getUTCDate()-(value.getUTCDay()+6)%7);
    const last=parseDay(target);
    last.setUTCMonth(last.getUTCMonth()+1,0);
    const count=month?Math.ceil(((last-value)/86400000+1)/7)*7:7;
    return Array.from({length:count},(_,i)=>{
        const key=shiftDay(dateKey(value),i);
        return {date:key,day:Number(key.slice(-2)),inMonth:key.slice(0,7)===target.slice(0,7),...(scheduleVisible.value?projection?.calendar?.find(d=>d.date===key):{}),team:teamEnabled.value?projection?.team_overlay?.calendar?.find(d=>d.date===key):undefined};
    });
}
const dateCells = computed(()=>buildDateCells(true));
const scheduleDays = computed(()=>{
    const cells=dateCells.value;
    const anchorIndex=cells.findIndex(cell=>cell.date===scheduleAnchor.value);
    const index=anchorIndex>=0?anchorIndex:Math.max(0,cells.findIndex(cell=>cell.date===selected.value));
    const start=Math.max(0,Math.min(index,cells.length-3));
    return cells.slice(start,start+3).map(cell=>({
        ...cell,stateLabel:cell.state?calendarStateLabel(cell):null,
        items:calendarMonthEvents.value.filter(event=>event.start<=cell.date&&event.end>=cell.date)
            .flatMap(event=>event.type==='tasks'?(event.schedule_items??[{...event,url:null}]):event.type==='personal_work'?[event]:[]),
    }));
});
const scheduleLoading=computed(()=>!Array.isArray(calendarProjection.value?.month_events)&&phase.value!=='error'&&phase.value!=='offline');
function stepSchedule(direction){
    const target=shiftDay(scheduleDays.value[0]?.date||selected.value,direction*3);
    scheduleAnchor.value=target;selectDate(target);
}
const monthPages=computed(()=>{
    const center={offset:0,target:selected.value,weeks:weeks.value,markers:calendarMarkers.value};
    if(!monthOpen.value)return [center];
    return [-1,0,1].flatMap(offset=>{
        if(offset===0)return [center];
        const target=adjacentMonth(selected.value,offset);
        if(!target)return [];
        const projection=projectionForMonth(target);
        const cells=buildDateCells(true,target,projection),events=monthEventsFor(projection);
        return [{offset,target,weeks:calendarWeeksFor(cells,events),markers:markersFor(cells,events,target)}];
    });
});
function selectDate(value) {if (value !== selected.value) trisHaptics.light(); selectedDate.value=value;openDayEvents.value={};showPeople.value=false;showRegular.value=false;}
function stepDate(direction) {
    if(!monthOpen.value){settleWeek(direction,frame.value?.clientWidth||window.innerWidth);return;}
    settleMonth(direction,frame.value?.clientWidth||window.innerWidth);
}
function setScope(value,id=null) {
    scope.value=value;employee.value=id;
}
watch([selectedDate,scope,employee,monthOpen,weekOpen,teamRequested,statsPeriod],()=>{
    if (!props.focusMode || disposed) return;
    if (controller) {refreshPending=true;controller.abort();} else refresh();
},{flush:'post'});
const pendingTask = ref(null);
const undoNotice = ref(null);
let undoTimer;
function offerPlannerUndo(message, action){
    clearTimeout(undoTimer);
    undoNotice.value={message,action};
    undoTimer=setTimeout(()=>{undoNotice.value=null;},7000);
}
function undoPlannerAction(){
    if(pendingTask.value!==null || phase.value!=='ready' || !undoNotice.value)return;
    const action=undoNotice.value.action;
    clearTimeout(undoTimer);undoNotice.value=null;
    void action();
}
const taskError = ref('');
const avatarFailed = ref(false);
let gesture = null, skipClickUntil = 0;
const expandedTop = '0px';
const motionProgress = computed(() => dragTop.value !== null && frame.value?.clientHeight
    ? Math.max(0, Math.min(1,1-dragTop.value/Math.max(1,restingPosition.value)))
    : expanded.value ? 1 : 0);
const panelTop = computed(() => dragTop.value !== null ? dragTop.value+'px' : expanded.value ? expandedTop : restingTop.value===null?'56%':restingTop.value+'px');
watch([monthOpen,scope,selected],()=>{if(plannerScroll.value) plannerScroll.value.scrollTop=0;},{flush:'post'});
watch(expanded,open=>{if(!open){if(plannerScroll.value) plannerScroll.value.scrollTop=0;measureFocus();}},{flush:'post'});
function topLimit() { return 0; }
function closePlanner() {
    expanded.value=false;
    monthOpen.value=false;weekOpen.value=false;overdueOpen.value=false;lastPersonalEmployee.value=null;settleTimeline();
    selectedDate.value='';
    dragTop.value=null;gesture=null;skipClickUntil=0;
    setScope('mine');resetCalendarView();
}
const tasks = computed(() => snapshot.value?.focus?.tasks ?? []);
const liveToday = computed(() => !expanded.value || (scope.value==='mine' && selected.value===todayKey.value));
const liveGroups = computed(() => groupPlannerTasks(expanded.value ? plannerTasks.value : tasks.value, clock.value.getTime()));
const fullListVisible = computed(() => expanded.value || (dragTop.value!==null && dragTop.value<restingPosition.value-1));
const showOverdue = computed(() => fullListVisible.value && !monthOpen.value && liveToday.value && liveGroups.value.overdue.length>0);

const plannerRows = computed(() => {
    if(monthOpen.value) return [...plannerTasks.value].sort((a,b)=>Number(!!(a.done||a.archived))-Number(!!(b.done||b.archived)));
    if(!fullListVisible.value) return tasks.value.filter(task=>!task.done&&!task.archived);
    if(!liveToday.value) return [...plannerTasks.value].sort((a,b)=>Number(!!(a.done||a.archived))-Number(!!(b.done||b.archived)));
    const groups = liveGroups.value;
    return [...groups.active, ...groups.upcoming, ...groups.untimed, ...(showOverdue.value ? groups.overdue : [])];
});
const visibleTasks = computed(() => plannerRows.value.filter(task=>!task.plannerSeparator));
watch([expanded,selected,scope,monthOpen],()=>{overdueOpen.value=false;});
const openSubtasks = ref(null);
watch([selected, scope, monthOpen], () => { openSubtasks.value = null; });
watch(visibleTasks, rows => {
    if (!rows.some(row => row.id === openSubtasks.value && row.subtasks?.length)) openSubtasks.value = null;
});
function openTaskRow(event, task) {
    if (!task.subtasks?.length) return openTask(event, task);
    event.preventDefault();
    openSubtasks.value = openSubtasks.value === task.id ? null : task.id;
    nextTick(measureScrollFade);
}
const taskDetailSheet=ref(null);
const taskDetail=ref(null);
const recommendationEntries=ref([]);
const editingRecommendation=ref(null);
const recommendationBody=ref('');
const recommendationError=ref('');
const recommendationSaving=ref(false);
const recommendationMedia=ref([]);
const recommendationMediaLoading=ref(false);
const recommendationUploading=ref(false);
const recommendationUploadProgress=ref(0);
const recommendationPublishing=ref(false);
const recommendationSavedBody=ref('');
const recommendationDirty=computed(()=>!!editingRecommendation.value && recommendationBody.value.trim()!==recommendationSavedBody.value);
let recommendationTimer=null, recommendationInFlight=null, recommendationLoadSerial=0;
function recommendationUrl(value){return destination({action:{type:'navigate',url:value}});}
async function recommendationRequest(value,method='GET',body=null){
    const url=recommendationUrl(value);
    const token=document.querySelector('meta[name="csrf-token"]')?.content;
    if(!url||!token)throw new Error('Не удалось открыть рекомендации. Обновите страницу.');
    const headers={Accept:'application/json','X-CSRF-TOKEN':token};
    if(body!==null && !(body instanceof FormData)){headers['Content-Type']='application/json';body=JSON.stringify(body);}
    const request=new AbortController();
    const timeout=setTimeout(()=>request.abort(),15000);
    let response;
    try{response=await fetch(url,{method,credentials:'same-origin',cache:'no-store',redirect:'error',headers,body,signal:request.signal,keepalive:method==='POST'&&typeof body==='string'});}
    catch(error){throw new Error(error.name==='AbortError'?'Сервер не ответил. Повторите попытку.':'Не удалось связаться с сервером.');}
    finally{clearTimeout(timeout);}
    const data=await response.json().catch(()=>({}));
    if(!response.ok)throw new Error(response.status===413?'Файл слишком большой для сервера. Выберите более короткое видео.':actionErrorMessage(response.status,'Не удалось сохранить рекомендации.',data.errors));
    return data;
}
async function chooseRecommendation(item){
    clearTimeout(recommendationTimer);
    const serial=++recommendationLoadSerial;
    editingRecommendation.value=item;
    recommendationBody.value=item.body||'';
    recommendationSavedBody.value=recommendationBody.value.trim();
    recommendationMedia.value=[];
    recommendationError.value='';
    recommendationMediaLoading.value=true;
    try{
        const data=await recommendationRequest(item.media_url);
        if(serial!==recommendationLoadSerial || editingRecommendation.value?.id!==item.id)return;
        recommendationMedia.value=data.media??[];
        // A refreshed server draft may be newer than the planner snapshot.
        // Never replace text already typed into the current editor.
        if(!recommendationDirty.value && !recommendationInFlight && typeof data.body==='string'){
            recommendationBody.value=data.body;
            recommendationSavedBody.value=data.body.trim();
            recommendationEntries.value=recommendationEntries.value.map(entry=>entry.id===item.id?{...entry,body:data.body}:entry);
        }
    }catch(error){if(serial===recommendationLoadSerial && editingRecommendation.value?.id===item.id)recommendationError.value=error.message;}
    finally{if(serial===recommendationLoadSerial)recommendationMediaLoading.value=false;}
}
function rememberRecommendationEntries(){
    const id=taskDetail.value?.id;
    for(const scope of [snapshot.value?.focus,snapshot.value?.planner]){
        const task=scope?.tasks?.find(entry=>entry.id===id);
        if(task){task.recommendations=[...recommendationEntries.value];task.subtitle='Ожидают заполнения: '+recommendationEntries.value.length;}
    }
    props.rememberSnapshot?.(snapshot.value);
}
function queueRecommendationSave(){
    clearTimeout(recommendationTimer);
    recommendationTimer=setTimeout(()=>void flushRecommendation(),900);
}
async function flushRecommendation(){
    clearTimeout(recommendationTimer);
    while(recommendationInFlight)await recommendationInFlight;
    const item=editingRecommendation.value;
    if(!item||!recommendationDirty.value)return true;
    const body=recommendationBody.value.trim();
    recommendationSaving.value=true;
    recommendationError.value='';
    recommendationInFlight=(async()=>{
        try{
            await recommendationRequest(item.save_url,'POST',{body,publish:false});
            recommendationSavedBody.value=body;
            recommendationEntries.value=recommendationEntries.value.map(entry=>entry.id===item.id?{...entry,body}:entry);
            rememberRecommendationEntries();
            return true;
        }catch(error){recommendationError.value=error.message;return false;}
        finally{recommendationSaving.value=false;}
    })();
    const request=recommendationInFlight;
    const result=await request;
    if(recommendationInFlight===request)recommendationInFlight=null;
    if(result&&recommendationDirty.value)queueRecommendationSave();
    return result;
}
async function openRecommendationLink(value){
    const url=recommendationUrl(value);
    if(url&&!recommendationUploading.value&&!recommendationPublishing.value&&await flushRecommendation()&&!recommendationDirty.value&&editingRecommendation.value){
        window.location.assign(url);
    }
}
async function backToRecommendations(){
    if(recommendationUploading.value||recommendationPublishing.value)return;
    if(!await flushRecommendation()||recommendationDirty.value)return;
    recommendationLoadSerial++;
    recommendationMediaLoading.value=false;
    editingRecommendation.value=null;
    recommendationError.value='';
}
function beforeRecommendationClose(event){
    if(taskDetail.value?.kind!=='control_recommendations'||!editingRecommendation.value)return;
    if(recommendationUploading.value||recommendationPublishing.value){event.preventDefault();return;}
    if(recommendationDirty.value||recommendationSaving.value){
        event.preventDefault();
        void (async()=>{if(await flushRecommendation()&&!recommendationDirty.value)taskDetailSheet.value?.close();})();
    }
}
async function saveRecommendation(publish){
    const item=editingRecommendation.value;
    if(!publish){await flushRecommendation();return;}
    if(!item||recommendationPublishing.value||recommendationUploading.value||!recommendationBody.value.trim())return;
    recommendationPublishing.value=true;recommendationError.value='';
    try{
        if(!await flushRecommendation()||recommendationDirty.value)return;
        await recommendationRequest(item.save_url,'POST',{body:recommendationBody.value.trim(),publish:true});
        recommendationEntries.value=recommendationEntries.value.filter(entry=>entry.id!==item.id);
        rememberRecommendationEntries();
        if(!recommendationEntries.value.length && snapshot.value){
            const id=taskDetail.value?.id;
            for(const scope of [snapshot.value.focus,snapshot.value.planner])if(scope?.tasks)scope.tasks=scope.tasks.filter(entry=>entry.id!==id);
        }
        editingRecommendation.value=null;
        if(!recommendationEntries.value.length)taskDetailSheet.value?.close();
        if(controller){refreshPending=true;controller.abort();}else await refresh();
    }catch(error){recommendationError.value=error.message;}finally{recommendationPublishing.value=false;}
}
async function uploadRecommendationFile(item,file){
    const base=recommendationUrl(item.media_url);
    const token=document.querySelector('meta[name="csrf-token"]')?.content;
    if(!base||!token)throw new Error('Не удалось начать загрузку.');
    const bytes=crypto.getRandomValues(new Uint8Array(16));
    bytes[6]=(bytes[6]&15)|64;bytes[8]=(bytes[8]&63)|128;
    const hex=Array.from(bytes,b=>b.toString(16).padStart(2,'0')).join('');
    const id=hex.slice(0,8)+'-'+hex.slice(8,12)+'-'+hex.slice(12,16)+'-'+hex.slice(16,20)+'-'+hex.slice(20);
    const size=512*1024;
    let data={};
    for(let offset=0,index=0;offset<file.size;offset+=size,index++){
        const end=Math.min(offset+size,file.size);
        const response=await fetch(base+'/chunks/'+id+'/'+index,{
            method:'PUT',credentials:'same-origin',cache:'no-store',redirect:'error',
            headers:{Accept:'application/json','Content-Type':'application/octet-stream','X-CSRF-TOKEN':token,
                'X-Upload-Size':String(file.size),'X-Upload-Name':encodeURIComponent(file.name)},
            body:file.slice(offset,end),
        });
        data=await response.json().catch(()=>({}));
        if(!response.ok)throw new Error(actionErrorMessage(response.status,'Не удалось загрузить файл. Выберите его повторно.',data.errors));
        recommendationUploadProgress.value=Math.round(end/file.size*100);
    }
    if(!data.complete)throw new Error('Сервер не подтвердил загрузку.');
    return data;
}
async function addRecommendationMedia(event){
    const files=Array.from(event.target.files||[]);event.target.value='';
    const item=editingRecommendation.value;
    if(!item||!files.length||recommendationUploading.value||recommendationPublishing.value)return;
    recommendationUploading.value=true;recommendationError.value='';
    try{
        if(!await flushRecommendation()||recommendationDirty.value)return;
        for(const file of files){
            if(!file.size||file.size>256*1024*1024)throw new Error('Размер файла должен быть от 1 байта до 256 МБ.');
            if(recommendationMedia.value.length>=10)throw new Error('Не более 10 материалов на контроль.');
            recommendationUploadProgress.value=0;
            const data=await uploadRecommendationFile(item,file);
            recommendationMedia.value=data.media??[];
        }
    }catch(error){recommendationError.value=error.message;}finally{recommendationUploading.value=false;}
}
async function removeRecommendationMedia(media){
    if(!media.delete_url||recommendationUploading.value||recommendationPublishing.value)return;
    recommendationUploading.value=true;recommendationError.value='';
    try{
        const data=await recommendationRequest(media.delete_url,'DELETE');
        recommendationMedia.value=data.media??[];
    }catch(error){recommendationError.value=error.message;}finally{recommendationUploading.value=false;}
}
function opensTaskDetails(task){return task.kind==='general'||task.detail_sheet===true;}
function openTask(event,task){
    if(opensTaskDetails(task)){
        event.preventDefault();
        taskDetail.value=task;
        if(task.kind==='control_recommendations'){
            recommendationEntries.value=[...(task.recommendations??[])];
            recommendationLoadSerial++;
            recommendationMediaLoading.value=false;
            editingRecommendation.value=null;
            recommendationError.value='';
        }
        nextTick(()=>taskDetailSheet.value?.dispatchEvent(new Event('tris-sheet-open',{bubbles:true})));
        return;
    }
    if(task.url)go(event,task.url,task.kind);
}
function formatTaskDate(value,withTime=true){
    const time=Date.parse(value||'');
    return Number.isFinite(time)?new Intl.DateTimeFormat('ru-RU',{timeZone:'Europe/Rome',day:'numeric',month:'long',...(withTime?{hour:'2-digit',minute:'2-digit'}:{})}).format(time):'';
}
function taskOverdue(task) {
    const state = plannerTaskState(task, clock.value.getTime());
    return state === 'overdue' || (task.daily_state === 'active' && state === 'active' && task.overdue === true);
}
function taskIsActive(task) { return liveToday.value && plannerTaskState(task, clock.value.getTime()) === 'active'; }
function isLiveOverdue(task) { return liveToday.value && plannerTaskState(task, clock.value.getTime()) === 'overdue'; }
function plannerTaskTime(task) { return isLiveOverdue(task) ? plannerOverdueLabel(task, clock.value.getTime()) : task.time; }
watch([visibleTasks,expanded,monthOpen],measureScrollFade,{flush:'post'});
const calendar = computed(() => snapshot.value?.focus?.calendar ?? null);
const monthTitle = computed(() => new Intl.DateTimeFormat('ru-RU', {month:'long',year:'numeric',timeZone:timezone}).format(date.value));
const calendarCells = computed(() => {
    if (!calendar.value?.length) return [];
    const first = new Date(calendar.value[0].date + 'T12:00:00Z');
    return Array((first.getUTCDay()+6)%7).fill(null).concat(calendar.value);
});
const eventLabels = {workflow:'Рабочий процесс',tasks:'Задача',finance:'Финансы',holiday:'Праздник',peak:'Повышенная нагрузка',strike:'Забастовка',day_off:'Выходной',vacation:'Отпуск'};
const shiftLabels={good:'Нормальный состав',warning:'Неполный состав',critical:'Критическая нехватка',unknown:'График не подтверждён'};
function eventIcon(event){if(event.type==='personal_work')return 'calendar';return event.subtype==='birthday'?'birthday':event.subtype==='work_anniversary'?'anniversary':({day_off:'day_off',vacation:'vacation',tasks:'task',workflow:'request',finance:'finance',holiday:'holiday',peak:'peak',strike:'strike'})[event.type]||'calendar';}
const stateLabels = {
    planned_work:'Рабочий день', regular_day_off:'Выходной', approved_absence:'Отгул / отпуск',
    no_work:'Работа не назначена', unknown_schedule:'График неизвестен', not_employed:'До начала работы',
};
function calendarStateLabel(day) {
    if (!day) return 'График неизвестен';
    if (day.state === 'planned_work' && day.date > todayKey.value) return 'Запланирован рабочий день';
    return stateLabels[day.state] ?? shiftLabels[day.level] ?? 'График неизвестен';
}
function go(event, url, kind = null) {
    // Training is a normal navigation; do not cancel the native link.
    if (kind === 'onboarding' || (url && new URL(url, location.href).searchParams.get('guide') === '1')) return;
    if (!url || !props.focusMode || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    const target=new URL(url,location.href);
    if(target.origin===location.origin && target.pathname.replace(/\/$/,'')==='/tasks' && !target.searchParams.has('create')){
        event.preventDefault();
        selectedDate.value='';
        skipClickUntil=0;
        openPlanner(false);
        return;
    }
    if(target.origin===location.origin && target.pathname.replace(/\/$/,'')==='/profile/calendar'){
        event.preventDefault();
        selectedDate.value='';
        skipClickUntil=0;
        setScope('mine');
        openPlanner(true);
        return;
    }
    // Focus V2 has its own boot document; do not load it as a Livewire fragment.
    if(target.origin===location.origin && target.pathname.startsWith('/checks/control/focus-v2')){
        event.preventDefault();
        location.assign(target.href);
        return;
    }
    if(!window.Livewire?.navigate)return;
    event.preventDefault();
    window.Livewire.navigate(url);
}
const taskSwipe = ref(null);
// One gesture owner for the entire planner. Touch and mouse share the same
// axis lock; native scrolling remains available in the expanded list.
// Touch uses non-passive touch events: Android may cancel Pointer Events
// as soon as native vertical scrolling begins. Mouse uses Pointer Events.
// Both feed one axis-locked gesture and the same commit/cancel path.
function canSwipeDaily(task) {
    return !!task?.skip_url && pendingTask.value===null && phase.value==='ready';
}
function canSwipeComplete(task) {
    return !!task?.editable && !['shift_plan','shift_close','control_recommendations'].includes(task.kind) && pendingTask.value===null && phase.value==='ready';
}
function startPlannerGesture(id,x,y,target) {
    if (!frame.value || !panel.value) return;
    // A previous pointer can be cancelled by the WebView while the sheet moves.
    // A fresh single-pointer gesture must never be blocked by that stale state.
    if (gesture) endPlannerGesture(gesture.id,gesture.x,gesture.y,true);
    skipClickUntil=0;
    if (entrancePending || entranceActive.value || entranceAnimations.size) cancelEntrance();
    if (target.closest('input,textarea,select,.tris-focus-calendar-field,.tris-subtasks,.tris-calendar-expand-handle,.tris-calendar-filters,.tris-calendar-context-switch,.planner-hours')) return;
    const row=target.closest('[data-planner-task]');
    const task=row ? visibleTasks.value.find(t=>String(t.id)===row.dataset.plannerTask) : null;
    const fromDate=!!target.closest('.tris-focus-shared-date');
    const header=fromDate || !!target.closest('.tris-focus-panel-header');
    if (!header && !target.closest('.tris-focus-scroll')) return;
    gesture={id,x,y,top:panel.value.getBoundingClientRect().top-frame.value.getBoundingClientRect().top,open:expanded.value,header,level:stableTimelineLevel.value,atTop:!!header || (plannerScroll.value?.scrollTop ?? 0)<=0,task,mode:null};
    skipClickUntil=0;
}
function updatePlannerGesture(id,x,y,canClaim) {
    const g=gesture;
    if (!g || g.id!==id) return false;
    const dx=x-g.x,dy=y-g.y;
    if (!g.mode) {
        if (Math.max(Math.abs(dx),Math.abs(dy))<6) return false;
        if (Math.abs(dx)>Math.abs(dy)*1.25) {
            if (g.task && (canSwipeDaily(g.task) || canSwipeComplete(g.task) || g.task.apartment_chat_url)) g.mode='task';
            else {gesture=null;return false;}
        } else if (Math.abs(dy)>Math.abs(dx)*1.25) {
            g.mode=plannerVerticalOwner({open:g.open,header:g.header,atTop:g.atTop,dy});
            if (!g.mode) {gesture=null;return false;}
        } else return false;
        if (!canClaim) {gesture=null;return false;}
    }
    if (!canClaim) {endPlannerGesture(id,x,y,true);return false;}
    if (g.mode==='task') {
        const canComplete=canSwipeDaily(g.task) || canSwipeComplete(g.task);
        const limit=frame.value.clientWidth;
        const offset=dx>0 ? (canComplete?Math.min(limit,dx):0) : (g.task.apartment_chat_url?Math.max(-limit,dx):0);
        taskSwipe.value={id:g.task.id,offset};
    }
    else if (g.mode==='panel') dragTop.value=Math.max(0,Math.min(restingPosition.value,g.top+dy));
    else if (g.mode==='timeline' && g.level<2) previewTimeline(plannerTimelineProgress(g.level,dy));
    return true;
}
function endPlannerGesture(id,x,y,cancelled=false) {
    const g=gesture;
    if (!g || g.id!==id) return false;
    gesture=null;
    const dx=x-g.x,dy=y-g.y;
    taskSwipe.value=null;
    dragTop.value=null;
    let next=null;
    if (!cancelled && g.mode==='timeline') {
        next=plannerDockSwipe({dx,dy,month:monthOpen.value,week:weekOpen.value});
        commitPlannerLevel(next);
    }
    if (!cancelled && g.mode==='panel') {
        next=g.open && dy>=36 ? 'close' : plannerSwipeTarget({expanded:g.open,direction:dy<0?'up':'down',distance:dy});
        if(next==='close') closePlanner(); else commitPlannerLevel(next);
    }
    settleTimeline(cancelled||!next);
    if (g.mode) skipClickUntil=performance.now()+350;
    if (!cancelled && g.mode==='task') {
        if (dx>=72 && canSwipeDaily(g.task)) void skipDailyForm(g.task);
        else if (dx>=72 && canSwipeComplete(g.task)) void mark(g.task);
        else if (dx<=-72 && /^https:\/\/t\.me\/c\/\d+\/\d+$/.test(g.task.apartment_chat_url || '')) {
            window.location.assign(g.task.apartment_chat_url);
        }
    }
    return !!g.mode;
}
function beginDrag(event) {
    if (event.pointerType==='touch' || !event.isPrimary || event.button!==0) return;
    startPlannerGesture(event.pointerId,event.clientX,event.clientY,event.target);
}
function moveDrag(event) {
    if (event.pointerType==='touch') return;
    if (updatePlannerGesture(event.pointerId,event.clientX,event.clientY,true)) {
        if (!event.currentTarget.hasPointerCapture?.(event.pointerId)) event.currentTarget.setPointerCapture?.(event.pointerId);
        if (event.cancelable) event.preventDefault();
    }
}
function finishDrag(event,cancelled=false) {
    if (event.pointerType==='touch') return;
    endPlannerGesture(event.pointerId,event.clientX,event.clientY,cancelled);
}
function plannerTouchStart(event) {
    if (event.touches.length!==1) {
        if (gesture) endPlannerGesture(gesture.id,gesture.x,gesture.y,true);
        return;
    }
    const t=event.touches[0];
    startPlannerGesture('touch:'+t.identifier,t.clientX,t.clientY,event.target);
}
function plannerTouchMove(event) {
    if (!gesture || event.touches.length!==1) return;
    const t=event.touches[0];
    if (updatePlannerGesture('touch:'+t.identifier,t.clientX,t.clientY,event.cancelable)) event.preventDefault();
}
function plannerTouchEnd(event,cancelled=false) {
    if (!gesture) return;
    const t=Array.from(event.changedTouches).find(t=>'touch:'+t.identifier===gesture.id);
    if (!t) return;
    if (endPlannerGesture('touch:'+t.identifier,t.clientX,t.clientY,cancelled) && event.cancelable) event.preventDefault();
}
let wheelLockUntil=0;
function plannerWheel(event) {
    if (expanded.value || event.ctrlKey || Math.abs(event.deltaY)<=Math.abs(event.deltaX) || !event.cancelable) return;
    if (performance.now()<wheelLockUntil) {event.preventDefault();return;}
    if (!expanded.value && event.deltaY>0) {
        event.preventDefault();openPlanner(false);wheelLockUntil=performance.now()+450;
    }
}
function suppressPlannerClick(event) {
    if (performance.now() < skipClickUntil) { event.preventDefault(); event.stopPropagation(); }
}
function openPlanner(showMonth=false) {
    if(performance.now()<skipClickUntil) return;
    const returningFromMonth = monthOpen.value && !showMonth;
    if(!expanded.value && !showMonth)weekOpen.value=false;
    expanded.value=true;
    monthOpen.value=showMonth===true;
    if(returningFromMonth)weekOpen.value=false;
    if (!monthOpen.value) {
        setScope('mine');resetCalendarView();
    }
}
function backPlanner(){
    if(monthOpen.value)revealWeek();
    else if(weekOpen.value)weekOpen.value=false;
    else closePlanner();
}
function commitPlannerLevel(target){
    if(target==='week')revealWeek();
    else if(target==='hide-week')weekOpen.value=false;
    else if(target==='calendar')openCalendar('mine');
    else if(target==='month')openPlanner(false);
    else if(target==='tasks')openPlanner(false);
    else if(target==='home')backPlanner();
}
function revealWeek(){
    if(!expanded.value)return;
    if(monthOpen.value)openPlanner(false);
    weekOpen.value=true;
}
let dockDrag = null;
function startDockGesture(id,x,y){
    skipClickUntil=0;
    dockDrag={id,x,y,axis:null,level:stableTimelineLevel.value};
}
function moveDockGesture(id,x,y){
    if(dockDrag?.id!==id)return false;
    const dx=x-dockDrag.x,dy=y-dockDrag.y;
    dockDrag.axis=plannerDockAxis(dx,dy,dockDrag.axis);
    if(dockDrag.axis==='y' && (dockDrag.level>0||dy<0))
        previewTimeline(plannerTimelineProgress(dockDrag.level,dy));
    return dockDrag.axis==='y';
}
function endDockGesture(id,x,y,cancelled=false){
    if(dockDrag?.id!==id)return false;
    const drag=dockDrag;dockDrag=null;
    const dx=x-drag.x,dy=y-drag.y;
    const axis=plannerDockAxis(dx,dy,drag.axis);
    const target=!cancelled&&axis==='y'?plannerDockSwipe({dx,dy,month:monthOpen.value,week:weekOpen.value}):null;
    if(target)commitPlannerLevel(target);
    settleTimeline(!target);
    // A real drag must never activate the button where the gesture began.
    if(axis)skipClickUntil=performance.now()+350;
    return !!axis;
}
function beginDockDrag(event){
    if(event.pointerType==='touch'||!event.isPrimary||event.button!==0)return;
    startDockGesture(event.pointerId,event.clientX,event.clientY);
}
function moveDockDrag(event){
    if(event.pointerType==='touch')return;
    if(moveDockGesture(event.pointerId,event.clientX,event.clientY)){
        if(!event.currentTarget.hasPointerCapture?.(event.pointerId))event.currentTarget.setPointerCapture?.(event.pointerId);
        if(event.cancelable)event.preventDefault();
    }
}
function finishDockDrag(event,cancelled=false){
    if(event.pointerType==='touch')return;
    if(endDockGesture(event.pointerId,event.clientX,event.clientY,cancelled)&&event.cancelable)event.preventDefault();
}
function dockTouchStart(event){
    if(event.touches.length!==1){dockDrag=null;settleTimeline(true);return;}
    const t=event.touches[0];
    startDockGesture('touch:'+t.identifier,t.clientX,t.clientY);
}
function dockTouchMove(event){
    if(event.touches.length!==1){dockDrag=null;settleTimeline(true);return;}
    const t=event.touches[0];
    if(moveDockGesture('touch:'+t.identifier,t.clientX,t.clientY)&&event.cancelable)event.preventDefault();
}
function dockTouchEnd(event,cancelled=false){
    if(!dockDrag)return;
    const t=Array.from(event.changedTouches).find(t=>'touch:'+t.identifier===dockDrag.id);
    if(!t){if(cancelled){dockDrag=null;settleTimeline(true);}return;}
    if(endDockGesture('touch:'+t.identifier,t.clientX,t.clientY,cancelled)&&event.cancelable)event.preventDefault();
}
let guidePlannerState = null;
let lastGuideTarget = null;
function onAcademyGuideTarget(event) {
    if (!props.focusMode) return;
    const target = event.detail;
    if (!['academy-focus','academy-focus-content','academy-planner','academy-tasks','academy-search','academy-requests','academy-checks','academy-base'].includes(target)) return;
    if (lastGuideTarget === target) return;
    lastGuideTarget = target;
    if (guidePlannerState === null) guidePlannerState = {expanded:expanded.value, month:monthOpen.value, week:weekOpen.value, scope:scope.value, employee:employee.value, date:selectedDate.value, context:calendarContext.value, display:calendarDisplay.value};
    cancelEntrance();
    skipClickUntil = 0;
    if (target === 'academy-tasks') {
        selectedDate.value = '';
        openPlanner(false);
    } else if (target === 'academy-planner') {
        closePlanner();
    } else if (expanded.value) {
        closePlanner();
    }
}
function onAcademyGuideClosed() {
    lastGuideTarget = null;
    if (!guidePlannerState) return;
    const previous=guidePlannerState;
    guidePlannerState=null;
    expanded.value=previous.expanded;
    monthOpen.value=previous.month;weekOpen.value=previous.week;
    selectedDate.value=previous.date;
    setScope(previous.scope,previous.employee);
    calendarContext.value=previous.context;calendarDisplay.value=previous.display;
}
function togglePanel() {
    if (performance.now()<skipClickUntil) return;
    if (monthOpen.value) {openPlanner(false);return;}
    if (!expanded.value) {openPlanner(false);return;}
    weekOpen.value=!weekOpen.value;
}
async function skipDailyForm(task) {
    if (pendingTask.value!==null || phase.value!=='ready' || !task.skip_url) return;
    pendingTask.value=task.id;
    const skip=task.daily_state!=='skipped';
    taskError.value='';
    try {
        const url=destination({action:{type:'navigate',url:task.skip_url}});
        const token=document.querySelector('meta[name="csrf-token"]')?.content;
        if(!url || !token) throw new Error('Missing daily task action');
        const response=await fetch(url,{method:'POST',credentials:'same-origin',redirect:'error',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':token},body:JSON.stringify({kind:task.kind,date:task.form_date,skip})});
        if(!response.ok){
            taskError.value=actionErrorMessage(response.status,'Не удалось изменить задачу. Обновите планер.');
            return;
        }
        if(disposed) return;
        const update=items=>items?.map(item=>item.id===task.id?{...item,archived:skip,daily_state:skip?'skipped':'active'}:item)??[];
        const data=snapshot.value;
        if(data?.focus)data.focus={...data.focus,tasks:update(data.focus.tasks)};
        if(data?.planner?.scope==='mine')data.planner={...data.planner,tasks:update(data.planner.tasks)};
        if(skip)offerPlannerUndo('Задача пропущена',()=>skipDailyForm({...task,daily_state:'skipped'}));
        props.rememberSnapshot?.(snapshot.value);
        if(controller){refreshPending=true;controller.abort();}else await refresh();
    } catch {
        if(!disposed)taskError.value=networkActionError(navigator.onLine,'Не удалось изменить задачу.');
    } finally {pendingTask.value=null;}
}
async function mark(task, subtask = null) {
    if (pendingTask.value!==null || phase.value!=='ready' || !task.editable) return;
    pendingTask.value=task.id;
    const done=!(subtask ?? task).done;
    const taskDate=todayKey.value;
    taskError.value='';
    try {
        const url = destination({action:{type:'navigate',url:subtask?.url ?? task.completion_url}});
        if (!url) throw new Error('Invalid task URL');
        const token = document.querySelector('meta[name="csrf-token"]')?.content;
        if (!token) { taskError.value=actionErrorMessage(419,'Не удалось сохранить отметку.'); return; }
        const response=await fetch(url,{method:'POST',credentials:'same-origin',redirect:'error',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':token},body:JSON.stringify({done})});
        if (!response.ok) {
            if (!disposed) { taskError.value=actionErrorMessage(response.status,'Не удалось сохранить отметку. Попробуй ещё раз.'); trisHaptics.error(); }
            return;
        }
        if (disposed) return;
        if (done) trisHaptics.success(); else trisHaptics.light();
        if(done && !subtask && task.kind!=='tea')offerPlannerUndo('Задача выполнена',()=>mark({...task,done:true}));
        // The successful POST is authoritative for this user's mark. Update
        // both representations immediately, then reconcile with a fresh GET.
        const data=snapshot.value;
        if(data?.date===taskDate){
            const update = items => items?.map(item => {
                if (item.id !== task.id) return item;
                if (item.kind==='tea') return {...item,done,editable:false};
                if (!subtask) return {...item, done, overdue:done ? false : item.overdue};
                return {...item, subtasks:item.subtasks?.map(row => row.id === subtask.id ? {...row, done} : row)};
            }) ?? [];
            if(data.focus)data.focus={...data.focus,tasks:update(data.focus.tasks)};
            if(data.planner?.scope==='mine'&&data.planner.date===taskDate){
                data.planner={...data.planner,tasks:update(data.planner.tasks)};
            }
        }
        props.rememberSnapshot?.(snapshot.value);
        if (controller) {
            refreshPending=true;
            // Keep the current request from overwriting the saved mark with
            // an older snapshot; the finally handler starts a fresh GET.
            controller.abort();
        } else await refresh();
    } catch {
        if (!disposed) { taskError.value=networkActionError(navigator.onLine,'Не удалось сохранить отметку. Попробуй ещё раз.'); trisHaptics.error(); }
    } finally {
        pendingTask.value=null;
    }
}

const timezone = 'Europe/Rome';
const date = computed(() => {
    const value = snapshot.value?.date;
    if (value && /^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return new Date(value + 'T12:00:00Z');
    }
    return clock.value;
});
const day = computed(() => new Intl.DateTimeFormat('ru-RU', { day: 'numeric', timeZone: timezone }).format(date.value));
const weekday = computed(() => new Intl.DateTimeFormat('ru-RU', { weekday: 'long', timeZone: timezone }).format(date.value));
const month = computed(() => new Intl.DateTimeFormat('ru-RU', { month: 'long', timeZone: timezone }).format(date.value));
const headerDate = computed(() => returningShiftDate.value ? parseDay(returningShiftDate.value) : expanded.value ? parseDay(selected.value) : date.value);
const headerDateNumber = computed(()=>new Intl.DateTimeFormat('ru-RU',{day:'numeric',timeZone:timezone}).format(headerDate.value));
const headerDateMonth = computed(()=>new Intl.DateTimeFormat('ru-RU',{month:'long',timeZone:timezone}).format(headerDate.value));
const headerDetails = computed(()=>plannerDateHeader(headerDate.value,clock.value,timezone));
const headerWeekday = computed(()=>headerDetails.value.weekday);
const headerDayLabel = computed(()=>headerDetails.value.day);
const headerMonth = computed(()=>headerDetails.value.month);
const headerYear = computed(()=>headerDetails.value.year);
const showHeaderYear = computed(()=>headerDetails.value.showYear);
const headerTimeline = computed(()=>expanded.value&&(weekOpen.value||monthOpen.value));
const headerMotion = ref('forward');
watch(headerDate,(next,previous)=>{headerMotion.value=next<previous?'backward':'forward';},{flush:'sync'});

function destination(segment) {
    const url = segment.action?.url;
    if (segment.action?.type !== 'navigate' || typeof url !== 'string' || !url.startsWith('/') || url.startsWith('//') || url.includes('\\')) return undefined;
    try {
        const target = new URL(url, location.origin);
        return target.origin === location.origin ? target.pathname + target.search + target.hash : undefined;
    } catch { return undefined; }
}

function schedule(delay = 30000) {
    clearTimeout(timer);
    if (!disposed && !document.hidden) timer = setTimeout(refresh, delay);
}

async function refresh() {
    if (disposed || controller || document.hidden) return;
    clock.value = new Date();
    if (!navigator.onLine) {
        cancelEntrance();
        phase.value = 'offline';
        return;
    }
    const request = new AbortController();
    controller = request;
    const timeout = setTimeout(() => request.abort(), 10000);
    try {
        const endpoint = new URL(props.endpoint, location.origin);
        if (props.focusMode && expanded.value) {
            endpoint.searchParams.set('planner_date',selected.value);
            endpoint.searchParams.set('scope',scope.value);
            endpoint.searchParams.set('stats_period',statsPeriod.value);
            if(teamRequested.value)endpoint.searchParams.set('include_team','1');
            if(scope.value==='employee' && employee.value!==null) endpoint.searchParams.set('employee',String(employee.value));
        }
        const response = await fetch(endpoint, {
            headers: { Accept: 'application/json' }, credentials: 'same-origin',
            cache: 'no-store', signal: request.signal, redirect: 'error',
        });
        if (disposed) return;
        if (response.status === 401 || response.status === 403) {
            cancelEntrance();
            snapshot.value = null;
            props.rememberSnapshot?.(null);
            calendarCache.value={};
            changed.value = new Set();
            phase.value = 'unavailable';
            return;
        }
        if (!response.ok) throw new Error('Pulse unavailable');
        const next = await response.json();
        if (disposed || request.signal.aborted) return;
        if (next.schema_version !== 1 || !Array.isArray(next.segments) ||
            !next.segments.every(s => typeof s.id === 'string' && typeof s.text === 'string')) {
            throw new Error('Invalid Pulse snapshot');
        }
        const previous = snapshot.value;
        if (!previous || previous.version !== next.version) {
            const old = new Map(previous?.segments.map(s => [s.id, JSON.stringify(s)]) ?? []);
            changed.value = new Set(previous ? next.segments.filter(s => old.get(s.id) !== JSON.stringify(s)).map(s => s.id) : []);
        }
        if (next.planner?.date) {
            const key=calendarCacheKey(next.planner.scope,next.planner.scope==='employee'?next.planner.employee?.id:null,next.planner.date);
            calendarCache.value={...calendarCache.value,[key]:next.planner};
        }
        const revealOpening = entrancePending && !previous;
        if (revealOpening) void revealEntranceContent();
        snapshot.value = next;
        props.rememberSnapshot?.(next);
        if (!expanded.value) { selectedDate.value=''; scope.value='mine'; employee.value=null; }
        phase.value = 'ready';
        applyCalendarEntry();
        if (props.focusMode && new URLSearchParams(location.search).get('recommendations') === '1') {
            const url = new URL(location.href);
            const recommendationId=url.searchParams.get('recommendation');
            url.searchParams.delete('recommendations');
            url.searchParams.delete('recommendation');
            history.replaceState(history.state, '', url.pathname + url.search + url.hash);
            openPlanner(false);
            const task = next.focus?.tasks?.find(item=>item.kind==='control_recommendations');
            if(task) nextTick(()=>{
                openTask({preventDefault(){}},task);
                const item=task.recommendations?.find(entry=>String(entry.id)===recommendationId);
                if(item) void chooseRecommendation(item);
            });
        }
        const remaining = Date.parse(next.valid_until) - Date.now();
        schedule(Number.isFinite(remaining) ? Math.max(1000, Math.min(30000, remaining)) : 30000);
    } catch {
        if (disposed || (request.signal.aborted && refreshPending)) return;
        cancelEntrance();
        phase.value = navigator.onLine ? 'error' : 'offline';
        schedule(30000);
    } finally {
        clearTimeout(timeout);
        if (controller === request) controller = undefined;
        if (refreshPending && !disposed) { refreshPending=false; refresh(); }
    }
}

function onVisibility() {
    if (document.hidden) {
        if (recommendationDirty.value && !recommendationPublishing.value) void flushRecommendation();
        cancelEntrance();
        clearTimeout(timer);
        return;
    }
    refresh();
}
function onOffline() {
    cancelEntrance();
    clearTimeout(timer);
    phase.value = 'offline';
}
let widgetArrivalSequence = 0;
let widgetArrival = false;
async function onWidgetOpenHome(event) {
    if (!props.focusMode || disposed || location.origin !== 'http://127.0.0.1:8765') return;
    if (!document.querySelector('[data-tris-widget-session]')) return;
    const mode = event.detail?.mode;
    if (mode !== 'focus' && mode !== 'planner') return;
    event.preventDefault();
    // The launcher already animates the window. Commit the final panel state
    // without a second 440ms slide or a flash of the previous mode.
    cancelEntrance();
    const arrival = ++widgetArrivalSequence;
    const element = frame.value;
    widgetArrival = true;
    element?.classList.add('is-widget-arrival');
    skipClickUntil = 0;
    dragTop.value = null;
    gesture = null;
    if (mode === 'planner') {
        selectedDate.value = '';
        openPlanner(false);
    } else closePlanner();
    await nextTick();
    if (disposed || arrival !== widgetArrivalSequence) return;
    // Flush layout while the transition is disabled; works even while hidden,
    // where requestAnimationFrame may be suspended.
    if (element) {
        void element.offsetHeight;
        element.classList.remove('is-widget-arrival');
    }
    widgetArrival = false;
}
onMounted(() => {
    // DEV launcher widget uses the existing planner state, not a second planner.
    if (props.focusMode && location.origin === 'http://127.0.0.1:8765' &&
        new URLSearchParams(location.search).get('widget') === 'planner') {
        expanded.value = true;
        monthOpen.value = false;weekOpen.value=false;
        setScope('mine');
        resetCalendarView();
        const url = new URL(location.href);
        url.searchParams.delete('widget');
        history.replaceState(history.state, '', url.pathname + url.search + url.hash);
    }
    if (props.focusMode && location.origin === 'http://127.0.0.1:8765') {
        window.addEventListener('tris:widget-open-home', onWidgetOpenHome);
        window.dispatchEvent(new Event('tris:widget-home-ready'));
    }
    // Register after widget initial state so opening the app itself is silent.
    watch(expanded, () => {
        cancelEntrance();
        if (!disposed && props.focusMode && !widgetArrival) trisHaptics.light();
    });
    applyCalendarEntry();
    if (returningShiftDate.value) {
        if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) returningShiftDate.value=null;
        else requestAnimationFrame(()=>requestAnimationFrame(()=>{if(!disposed)returningShiftDate.value=null;}));
    }
    beginEntrance();
    if (props.focusMode && typeof ResizeObserver !== 'undefined') {
        focusResizeObserver=new ResizeObserver(()=>{measureFocus();measureScrollFade();});
        if(frame.value) focusResizeObserver.observe(frame.value);
        if(pulseContent.value) focusResizeObserver.observe(pulseContent.value);
        if(plannerScroll.value) focusResizeObserver.observe(plannerScroll.value);
        if(plannerContent.value) focusResizeObserver.observe(plannerContent.value);
    }
    measureFocus();
    if (props.focusMode) birthdayClock = setInterval(() => { clock.value = new Date(); }, 30000);
    document.fonts?.ready?.then(()=>{if(!disposed)measureFocus();});
    refresh();
    document.addEventListener('visibilitychange', onVisibility);
    window.addEventListener('online', refresh);
    window.addEventListener('offline', onOffline);
    window.addEventListener('pageshow', refresh);
    window.addEventListener('tris:academy-guide-completed', refresh);
    window.addEventListener('guide-step-target', onAcademyGuideTarget);
    window.addEventListener('tris:academy-guide-closed', onAcademyGuideClosed);
});
onBeforeUnmount(() => {
    clearTimeout(panelResizeTimer);
    clearTimeout(calendarLevelTimer);
    resetWeekGesture();
    resetMonthGesture();
    clearTimeout(undoTimer);
    clearTimeout(recommendationTimer);
    disposed = true;
    cancelEntrance();
    window.removeEventListener('tris:widget-open-home', onWidgetOpenHome);
    focusResizeObserver?.disconnect();
    clearTimeout(birthdayTimer);
    clearInterval(birthdayClock);
    clearTimeout(timer);
    controller?.abort();
    document.removeEventListener('visibilitychange', onVisibility);
    window.removeEventListener('online', refresh);
    window.removeEventListener('offline', onOffline);
    window.removeEventListener('pageshow', refresh);
    window.removeEventListener('tris:academy-guide-completed', refresh);
    window.removeEventListener('guide-step-target', onAcademyGuideTarget);
    window.removeEventListener('tris:academy-guide-closed', onAcademyGuideClosed);
});

const icons = {
    task: 'M9 12.75 11.25 15 15 9.75M9 3.75h6A2.25 2.25 0 0 1 17.25 6v.75H19.5v14.5h-15V6.75h2.25V6A2.25 2.25 0 0 1 9 3.75Z',
    calendar: 'M6 3v4m12-4v4M3.75 9h16.5M5.25 5.25h13.5A1.5 1.5 0 0 1 20.25 6.75v12A1.5 1.5 0 0 1 18.75 20.25H5.25a1.5 1.5 0 0 1-1.5-1.5v-12a1.5 1.5 0 0 1 1.5-1.5Z',
    request: 'M8 3.75h6.75l5 5V20.25H4.25V3.75H8m6.75 0v5h5M8 12h8m-8 4h6',
    control: 'M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z',
};
</script>

<template>
    <div ref="frame" :class="{ 'tris-focus-frame': focusMode, 'is-focus-dragging':focusMode && dragTop!==null, 'is-focus-open':focusMode && motionProgress>.65, 'is-focus-entrance': entranceActive, 'is-focus-timeline-dragging':timelineDrag!==null }" :style="focusMode?{'--focus-open-progress':motionProgress,'--focus-calendar-progress':headerCompactProgress,'--focus-large-date-opacity':calendarLabels.largeDate}:undefined">
    <BirthdayConfetti v-if="confettiVisible" />
    <header v-if="focusMode" class="tris-focus-shared-date" :data-no-page-swipe="expanded?'':undefined" :class="[headerMotion,{'is-compact-hidden':headerTimeline,'is-planner-header':expanded}]" :inert="headerTimeline" :aria-hidden="headerTimeline" :data-focus-date="returningShiftDate || (expanded ? selected : todayKey)" @click.capture="suppressPlannerClick" @pointerdown="beginDrag" @pointermove="moveDrag" @pointerup="finishDrag($event)" @pointercancel="finishDrag($event,true)" @lostpointercapture="finishDrag($event,true)" @touchstart.passive="plannerTouchStart" @touchmove="plannerTouchMove" @touchend="plannerTouchEnd($event)" @touchcancel="plannerTouchEnd($event,true)">
        <div class="tris-focus-date-group"><button type="button" class="tris-pulse-day tris-focus-date-button" data-guide-target="academy-planner" :aria-label="headerWeekday+', '+headerDayLabel+(showHeaderYear?' '+headerYear:'')+(monthOpen?', вернуться к задачам':!expanded?', открыть планер':weekOpen?', свернуть неделю':', раскрыть неделю')" :aria-expanded="weekOpen && !monthOpen" @click="togglePanel">
            <span class="tris-focus-date-number" aria-hidden="true">{{ headerDateNumber.padStart(2,'0') }}</span>
            </button>
        </div>
        <div class="tris-focus-month-meta">
            <button type="button" class="tris-focus-month-name" :aria-label="monthOpen ? 'Вернуться к неделе' : 'Открыть календарь'" :aria-expanded="monthOpen" @click="monthTap">
                <span>{{ headerDateMonth }}</span><span>{{ headerWeekday }}</span>
            </button>

            <span v-if="showHeaderYear" class="tris-focus-header-year">{{ headerYear }}</span>
        </div>
    </header>
    <section ref="pulseSection" class="tris-pulse" :class="{ 'tris-pulse-mobile': focusMode }" :style="focusMode ? {bottom: 'calc(100% - '+panelTop+')'} : undefined" :inert="focusMode && expanded && dragTop==null" aria-label="Пульс">
        <div v-if="!focusMode" class="tris-pulse-date">
            <div class="tris-pulse-day">
                <span>{{ day.padStart(2,'0') }}</span>
                <span class="tris-pulse-mascot-slot" aria-hidden="true"></span>
            </div>
            <div class="tris-pulse-date-meta">
                <span>{{ month }}</span>
                <span>{{ weekday }}</span>
            </div>
        </div>
        <div ref="pulseContent" data-guide-target="academy-focus-content" class="tris-pulse-content">
        <div v-if="snapshot || (focusMode && phase === 'loading' && displaySegments.length)" class="tris-pulse-copy" aria-live="polite" aria-atomic="true">
            <component
                v-for="segment in displaySegments"
                :key="focusMode && (segment.id === 'name' || segment.id === 'greeting') ? segment.id : segment.id + ':' + JSON.stringify(segment)"
                :data-focus-fact="segment.id !== 'greeting' && segment.id !== 'name' ? '' : undefined"
                :is="phase === 'ready' && destination(segment) ? 'a' : 'span'"
                :href="phase === 'ready' ? destination(segment) : undefined"
                @click="phase === 'ready' && go($event, destination(segment))"
                :class="{ 'tris-pulse-accent': segment.accent, 'tris-pulse-changed': changed.has(segment.id) && !(focusMode && (segment.id === 'name' || segment.id === 'greeting')), 'tris-pulse-name': focusMode && segment.id==='name' }"
            ><span v-if="focusMode && segment.id === 'name'" class="tris-pulse-avatar" :class="{ 'is-birthday': birthdayKey }"><span class="tris-pulse-avatar-photo"><span aria-hidden="true">{{ avatarInitial }}</span><img v-if="currentAvatar && !avatarFailed" :src="currentAvatar" alt="" @error="avatarFailed=true"></span><svg v-if="birthdayKey" class="tris-pulse-party-hat" viewBox="0 0 52 54" aria-hidden="true">
                    <defs>
                        <linearGradient id="tris-birthday-cone" x1="0" y1=".1" x2="1" y2=".6"><stop stop-color="#b9e8ff"/><stop offset=".35" stop-color="#60b6f5"/><stop offset=".75" stop-color="#347de0"/><stop offset="1" stop-color="#2356b6"/></linearGradient>
                        <radialGradient id="tris-birthday-pom" cx=".35" cy=".25"><stop stop-color="#fff5a8"/><stop offset=".65" stop-color="#ffce49"/><stop offset="1" stop-color="#e79a21"/></radialGradient>
                        <clipPath id="tris-birthday-clip"><path d="M25 7 6 42Q25 51 46 42Z"/></clipPath>
                    </defs>
                    <path d="M25 7 6 42Q25 51 46 42Z" fill="url(#tris-birthday-cone)"/>
                    <g clip-path="url(#tris-birthday-clip)" fill="#fff1a1"><path d="m8 17 42 17-3 7L5 24z"/><path d="m0 34 44 18-3 7L0 41z"/></g>
                    <path d="M25 10 12 40" stroke="#fff" opacity=".33" stroke-width="2.4" stroke-linecap="round"/>
                    <ellipse cx="26" cy="43" rx="20" ry="3" fill="#2356b6" opacity=".28"/>
                    <circle cx="25" cy="7" r="6" fill="url(#tris-birthday-pom)"/><circle cx="23" cy="5" r="1.7" fill="#fff7c0"/>
                </svg></span><span v-if="focusMode && segment.accent && iconTemplates[segment.icon]" class="tris-pulse-icon tris-focus-shared-icon" aria-hidden="true" v-html="iconTemplates[segment.icon]"></span><svg v-else-if="segment.accent && icons[segment.icon]" class="tris-pulse-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="icons[segment.icon]" /></svg>{{ segment.text }}</component>
        </div>
        <div v-else-if="phase === 'loading'" :class="focusMode ? '' : 'tris-pulse-skeleton'" role="status" aria-label="Загрузка Пульса">
            <template v-if="!focusMode"><span></span><span></span><span></span></template>
        </div>
        <div v-else class="tris-pulse-copy" role="status">
            {{ phase === 'offline' ? 'Нет подключения к интернету.' : 'Пульс пока недоступен.' }}
        </div>
        <div v-if="phase === 'error' || phase === 'offline'" class="tris-pulse-status">
            <span v-if="snapshot">{{ phase === 'offline' ? 'Нет сети · последние данные' : 'Не удалось обновить · последние данные' }}</span>
            <button v-if="phase === 'error'" type="button" @click="refresh">Повторить</button>
        </div>
        </div>
    </section>
    <section v-if="focusMode" ref="panel" class="tris-focus-panel" :class="{'is-dragging':dragTop!==null,'is-expanded':expanded,'is-panel-resizing':panelResizing||dragTop!==null}" :style="{top:panelTop}" :data-no-page-swipe="expanded?'':undefined" aria-label="Планер" @click.capture="suppressPlannerClick" @pointerdown="beginDrag" @pointermove="moveDrag" @pointerup="finishDrag($event)" @pointercancel="finishDrag($event,true)" @lostpointercapture="finishDrag($event,true)" @touchstart.passive="plannerTouchStart" @touchmove="plannerTouchMove" @touchend="plannerTouchEnd($event)" @touchcancel="plannerTouchEnd($event,true)" @wheel="plannerWheel">
        <div class="tris-focus-panel-header">
            <div class="tris-focus-compact-header" :style="{gridTemplateRows:calendarLabels.compactDate+'fr',opacity:calendarLabels.compactDate}"  :inert="!monthOpen" :aria-hidden="!monthOpen">
                <div class="tris-focus-compact-header-inner">
                    <button type="button" class="tris-focus-compact-month" :aria-label="headerMonth+' '+headerYear+(monthOpen?', вернуться к неделе':', открыть календарь')" :aria-expanded="monthOpen" @click="monthTap">
                        <span>{{ headerMonth }} <span v-if="showHeaderYear" class="tris-focus-compact-year">{{ headerYear }}</span></span>
                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true" :class="{'is-open':monthOpen}"><path d="m6 9 6 6 6-6" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </button>
                </div>
            </div>
            <div class="tris-timeline-reveal tris-calendar-context-reveal" :style="revealStyle(clamp01(timelineLevel-1))" :inert="!monthOpen||timelineMoving" :aria-hidden="!monthOpen||timelineMoving">
                <div class="tris-timeline-inner">
                    <div class="tris-calendar-context-switch" role="group" aria-label="Календарь">
                        <button type="button" :aria-pressed="personalContext" @click="setCalendarContext('personal')">Мой календарь</button>
                        <button type="button" :aria-pressed="!personalContext" @click="setCalendarContext('company')">TRIS</button>
                    </div>
                <button v-if="!personalContext&&scope==='employee'" type="button" class="tris-calendar-person-context tris-calendar-filters" @click="openCalendarFilters">{{ selectedCalendarPersonName }} <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m9 6 6 6-6 6" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
                </div>
            </div>
        </div>
        <div ref="plannerScroll" :data-guide-target="expanded && !monthOpen?'academy-tasks':undefined" class="tris-focus-scroll" :class="{'is-task-list':!monthOpen,'has-task-action':expanded,'is-compact-list':!expanded && dragTop===null}" :style="{'--focus-fade-top':scrollFade.top+'px','--focus-fade-bottom':scrollFade.bottom+'px'}" @scroll.passive="measureScrollFade">
        <PlannerHours v-if="isHours" :days="scheduleDays" :selected="selected" :today="todayKey" :clock="clock" :loading="scheduleLoading" :error="!scheduleLoading&&!calendarProjection?.month_events?(phase==='offline'?'Нет сети':'Не удалось загрузить расписание'):null" :work-week-url="snapshot?.focus?.work_week_url" @step="stepSchedule" @select="selectDate" @navigate="go" />
        <div v-if="expanded" v-show="!isHours" class="tris-focus-planner-calendar tris-calendar-morph" :class="{'is-timeline-moving':timelineMoving||weekRecentering||monthRecentering,'is-full-month':isFullMonth,'is-week-strip-mode':weekStripMode}" :style="{'--calendar-weeks':weeks.length,'--full-progress':fullMonthProgress,'--week-to-month':clamp01(timelineLevel-1),'--week-label-opacity':calendarLabels.week}">
            <div ref="monthViewport" class="tris-focus-month-swipe" :class="{'is-month-settling':monthSettling}" :style="{height:monthHeight===null?undefined:monthHeight+'px',transitionDuration:monthDuration+'ms'}" :inert="!weekOpen&&!monthOpen" :aria-hidden="!weekOpen&&!monthOpen" @touchstart.passive="monthTouchStart" @touchmove="monthTouchMove" @touchend="monthTouchEnd($event)" @touchcancel="monthTouchEnd($event,true)" @pointerdown="monthPointerDown" @pointermove="monthPointerMove" @pointerup="monthPointerUp($event)" @pointercancel="monthPointerUp($event,true)" @lostpointercapture="monthPointerUp($event,true)" @click.capture="suppressMonthClick" @keydown.left.prevent="stepDate(-1)" @keydown.right.prevent="stepDate(1)" :tabindex="weekOpen||monthOpen?0:-1" :aria-label="monthOpen?'Календарь. Свайп влево или вправо для смены месяца':'Неделя планера'">
                <div class="tris-focus-month-grid" :class="{'is-settling':monthSettling}" :style="{transform:monthOffset?'translate3d('+monthOffset+'px,0,0)':undefined,transitionDuration:monthDuration+'ms'}">
                <div v-for="monthPage in monthPages" :key="monthPage.offset" class="tris-focus-month-content" :data-month-offset="monthPage.offset" :class="{'is-adjacent-month':monthPage.offset!==0}" :style="{'--calendar-weeks':monthPage.weeks.length,'--month-page-offset':monthPage.offset*100+'%'}" :inert="monthPage.offset!==0" :aria-hidden="monthPage.offset!==0">
                <div class="tris-timeline-reveal tris-calendar-weekday-space" :style="{gridTemplateRows:clamp01(timelineLevel-1)+'fr',opacity:calendarLabels.month}" aria-hidden="true">
                    <div class="tris-timeline-inner"><div class="tris-calendar-weekday-page"><span v-for="label in weekLabels" :key="label">{{ label }}</span></div></div>
                </div>
                <div v-for="week in monthPage.weeks" :key="week.key" class="tris-timeline-reveal" :style="revealStyle(monthPage.offset===0?weekReveal(week):1)" :inert="!monthOpen&&!week.days.some(cell=>cell.date===selected)" :aria-hidden="!monthOpen&&!week.days.some(cell=>cell.date===selected)">
                    <div class="tris-timeline-inner"><div class="tris-focus-week" :class="{'is-week-strip':monthPage.offset===0&&weekStripMode&&week.days.some(cell=>cell.date===selected),'is-selected-week':monthPage.offset===0&&week.days.some(cell=>cell.date===selected)}">
                        <div v-if="monthPage.offset===0&&week.days.some(cell=>cell.date===selected)" class="tris-week-viewport" :class="{'is-week-interactive':weekOpen||monthOpen}" :inert="!weekOpen&&!monthOpen" :aria-hidden="!weekOpen&&!monthOpen" @touchstart.passive="weekTouchStart" @touchmove="weekTouchMove" @touchend="weekTouchEnd($event)" @touchcancel="weekTouchEnd($event,true)" @pointerdown="weekPointerDown" @pointermove="weekPointerMove" @pointerup="weekPointerUp($event)" @pointercancel="weekPointerUp($event,true)" @lostpointercapture="weekPointerUp($event,true)">
                            <div class="tris-week-rail" :class="{'is-settling':weekSettling}" :style="{transform:'translate3d(-100%,0,0) translateX('+weekOffset+'px)',transitionDuration:weekDuration+'ms'}">
                                <div v-for="page in weekPages" :key="page.offset" class="tris-week-page" :class="{'tris-focus-date-grid is-month':page.offset===0&&timelineLevel>1.001}" :inert="page.offset!==0" :aria-hidden="page.offset!==0">
                                    <button v-for="(cell,dayIndex) in page.offset===0?week.days:page.cells" :key="cell.date" type="button" class="tris-week-day" :class="[page.offset===0&&timelineLevel>1.001?cell.state:null,{'is-selected':cell.date===page.target,'is-today':cell.date===todayKey,'selected':page.offset===0&&timelineLevel>1.001&&cell.date===page.target,'outside':page.offset===0&&timelineLevel>1.001&&!cell.inMonth,'not-completed':cell.date>=todayKey,'is-future':cell.date>todayKey,'request-declined':timelineLevel>1.001&&cell.request_declined,'has-team-load':timelineLevel>1.001&&!!cell.team}]" :aria-pressed="cell.date===page.target" :aria-current="cell.date===todayKey?'date':undefined" :aria-label="cell.date+(monthOpen&&cell.state?' · '+calendarStateLabel(cell):'')+(monthOpen&&cell.team?' · Состав смены '+cell.team.working+' из '+cell.team.total:'')+(monthOpen&&cell.request_declined?' · заявка отклонена или отменена':'')" @click="monthOpen?selectCalendarDay(cell.date):selectDate(cell.date)">
                                        <span class="tris-week-day-number">{{ cell.day }}</span>
                                        <span class="tris-week-day-label" aria-hidden="true">{{ weekLabels[dayIndex] }}</span>
                                        <span v-if="page.offset===0&&timelineLevel>1" class="tris-calendar-markers" aria-hidden="true"><span v-for="tone in monthPage.markers[cell.date]" :key="tone" :class="'marker-'+tone"></span></span>
                                        <span v-if="page.offset===0&&timelineLevel>1&&cell.team" class="tris-team-load" :class="'team-'+cell.team.level" :title="'Состав смены '+cell.team.working+' из '+cell.team.total" aria-hidden="true"></span>
                                    </button>
                                </div>
                            </div>
                        </div>
                        <div v-else class="tris-focus-date-grid is-month" :inert="!monthOpen" :aria-hidden="!monthOpen">
                            <button v-for="cell in week.days" :key="cell.date" type="button" :class="[cell.state,{'selected':cell.date===monthPage.target,'outside':!cell.inMonth&&timelineLevel>1,'not-completed':cell.date>=todayKey,'is-today':cell.date===todayKey,'is-future':cell.date>todayKey,'request-declined':cell.request_declined,'has-team-load':!!cell.team}]" :aria-pressed="cell.date===monthPage.target" :aria-current="cell.date===todayKey?'date':undefined" :aria-label="cell.date+(cell.state?' · '+calendarStateLabel(cell):'')+(cell.team?' · Состав смены '+cell.team.working+' из '+cell.team.total:'')+(cell.request_declined?' · заявка отклонена или отменена':'')" @click="monthOpen?selectCalendarDay(cell.date):selectDate(cell.date)">
                                <span>{{ cell.day }}</span><span class="tris-calendar-markers" aria-hidden="true"><span v-for="tone in monthPage.markers[cell.date]" :key="tone" :class="'marker-'+tone"></span></span>
                                <span v-if="cell.team" class="tris-team-load" :class="'team-'+cell.team.level" :title="'Состав смены '+cell.team.working+' из '+cell.team.total" aria-hidden="true"></span>
                            </button>
                        </div>
                        <div class="tris-calendar-lane-reveal" :style="{gridTemplateRows:fullMonthProgress+'fr',opacity:fullMonthProgress}" :inert="!isFullMonth||timelineMoving" :aria-hidden="!isFullMonth||timelineMoving"><div class="tris-calendar-lane-inner">
                            <div v-for="(lane,index) in week.lanes.slice(0,expandedWeeks[week.key]?week.lanes.length:3)" :key="index" class="tris-focus-track">
                                <button v-for="event in lane" :key="event.id" type="button" :class="['tris-focus-bar','tone-'+eventTone(event)]" :style="{gridColumn:event.col+' / span '+event.span}" :title="event.title" @click="selectEvent(event,week)"><span v-if="iconTemplates[eventIcon(event)]" class="tris-focus-bar-icon" v-html="iconTemplates[eventIcon(event)]" aria-hidden="true"></span><span class="tris-focus-bar-title">{{ event.title }}</span></button>
                            </div>
                            <button v-if="week.lanes.length>3" type="button" class="tris-focus-more-events" @click="expandedWeeks={...expandedWeeks,[week.key]:!expandedWeeks[week.key]}">{{ expandedWeeks[week.key]?'Свернуть':'Ещё '+week.lanes.slice(3).reduce((n,l)=>n+l.length,0) }}</button>
                        </div></div>
                    </div></div>
                </div>
                </div>
                </div>
            </div>
            <div class="tris-timeline-reveal" :style="revealStyle(clamp01(timelineLevel-1))" :inert="!monthOpen||timelineDrag!==null" :aria-hidden="!monthOpen||timelineDrag!==null"><div class="tris-timeline-inner">
                <div v-if="!isFullMonth" class="tris-calendar-tools">
                    <button type="button" class="tris-calendar-expand-handle" :aria-expanded="isFullMonth" :aria-label="isFullMonth?'Свернуть до месяца и дня':'Развернуть месяц'" @pointerdown="beginCalendarHandle" @pointermove="moveCalendarHandle" @pointerup="endCalendarHandle($event)" @pointercancel="endCalendarHandle($event,true)" @lostpointercapture="endCalendarHandle($event,true)" @click="toggleCalendarDisplay"><span aria-hidden="true"></span></button>
                </div>

            </div></div>
        </div>
        <div ref="plannerContent" v-show="!isHours" class="tris-calendar-day-reveal" :class="{'is-timeline-moving':timelineMoving}" :style="{gridTemplateRows:(1-fullMonthProgress)+'fr',opacity:1-fullMonthProgress}" :inert="isFullMonth" :aria-hidden="isFullMonth"><div class="tris-timeline-inner tris-focus-panel-content">
            <template v-if="expanded && monthOpen">
                <p v-if="!currentPlanner" class="tris-focus-empty" role="status">{{ phase==='offline'?'Нет сети':phase==='error'?'Не удалось загрузить календарь':'Загрузка календаря…' }}</p>
                <template v-if="currentPlanner">
                    <p v-if="teamRequested && !teamSummary" class="tris-focus-empty" role="status">{{ phase==='offline'?'Нет сети':phase==='error'?'Не удалось загрузить команду':'Загрузка команды…' }}</p>
                     <div v-if="teamSummary" class="tris-focus-staff-summary">
                        <button type="button" class="tris-focus-shift-toggle" :aria-expanded="showPeople" aria-controls="tris-focus-staff-details" @click="showPeople=!showPeople">
                            <span class="tris-focus-shift-count" :class="'shift-text-'+(teamSelectedDay?.level||'unknown')">{{ teamSummary.cleaner.working }}<small>/{{ teamSummary.cleaner.total }}</small></span>
                            <span class="tris-focus-shift-copy"><span>Состав смены</span><small v-if="teamSelectedDay?.unknown">График подтверждён не полностью</small><small v-else-if="teamSelectedDay">{{ shiftLabels[teamSelectedDay.level] }}</small><small>Супервайзеры · {{ teamSummary.supervisor.working }}/{{ teamSummary.supervisor.total }}</small></span>
                            <svg class="tris-focus-shift-arrow" :class="{opened:showPeople}" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m6 9 6 6 6-6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </button>
                        <div id="tris-focus-staff-details" class="tris-focus-staff-collapse" :class="{opened:showPeople}" :inert="!showPeople" :aria-hidden="!showPeople">
                        <div class="tris-focus-staff-inner">
                        <section v-for="group in [{key:'cleaner',title:'Клинеры'},{key:'supervisor',title:'Супервайзеры'}]" :key="group.key" class="tris-focus-role-summary">
                            <div class="tris-focus-role-heading">
                                <span>{{ group.title }}</span>
                                <strong>{{ teamSummary[group.key].working }} <small>из {{ teamSummary[group.key].total }}</small></strong>
                            </div>
                            <p v-if="teamSummary[group.key].unknown" class="tris-focus-summary-note">График не подтверждён: {{ teamSummary[group.key].unknown }}</p>
                            <template v-if="group.key==='cleaner'">
                                <p v-if="teamSummary.cleaner.absent" class="tris-focus-absent-label">Не работают: {{ teamSummary.cleaner.absent }}</p>
                                <button v-for="person in teamSummary.cleaner.absent_people" :key="person.id" type="button" class="tris-focus-summary-person" @click="openCalendar('employee',person.id)">
                                    <span>{{ person.name }}</span><small>{{ person.label }}</small>
                                </button>
                                <p v-if="!teamSummary.cleaner.absent" class="tris-focus-summary-note">Нет подтверждённых отсутствий</p>
                            </template>
                            <template v-else>
                                <button v-for="person in teamSummary.supervisor.people" :key="person.id" type="button" class="tris-focus-summary-person" @click="openCalendar('employee',person.id)">
                                    <span>{{ person.name }}</span><small :class="person.state==='planned_work'?'shift-text-good':person.state==='unknown_schedule'?'shift-text-unknown':'shift-text-personal'">{{ person.label }}</small>
                                </button>
                            </template>
                        </section>
                        </div>
                        </div>
                    </div>

                    <component v-if="scheduleVisible && selectedDay" :is="canEditSelectedDay?'button':'div'" :type="canEditSelectedDay?'button':undefined" class="tris-focus-day-status" :class="{'is-editable':canEditSelectedDay}" :aria-label="canEditSelectedDay?'Изменить день: '+calendarStateLabel(selectedDay):undefined" @click="canEditSelectedDay&&editDay()">
                        <span class="tris-focus-day-dot" :class="selectedDay.state" aria-hidden="true"></span>
                        <span class="tris-focus-day-label">{{ manualDayOff?'Внеплановый выходной':calendarStateLabel(selectedDay) }}</span>
                        <svg v-if="canEditSelectedDay" class="tris-focus-day-chevron" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m9 6 6 6-6 6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </component>
                    <section v-if="scheduleVisible && requestHistory.length" class="tris-focus-request-history" aria-label="История заявок">
                        
                        <article v-for="item in requestHistory" :key="item.id" class="tris-focus-request-entry">
                            <div class="tris-focus-request-heading">
                                <strong>{{ item.type==='manual_adjustment'?(item.state==='regular_day_off'?'Внеплановый выходной':'Изменение графика'):item.type==='vacation'?'Отпуск':'Заявка на выходной' }}</strong>
                                <span v-if="item.superseded||item.status!=='approved'" :class="'request-'+(item.superseded?'superseded':item.status)">{{ requestStatus(item) }}</span>
                            </div>
                            <p><template v-if="item.type==='manual_adjustment'">Причина: </template>{{ item.reason || 'Причина не указана' }}</p>
                            <p v-if="item.admin_comment" class="tris-focus-request-comment">Комментарий: {{ item.admin_comment }}</p>
                            <small v-if="item.reviewer_name || item.reviewed_at">{{ item.reviewer_name }}<template v-if="item.reviewer_name && item.reviewed_at"> · </template>{{ item.reviewed_at ? new Date(item.reviewed_at).toLocaleDateString('ru-RU',{timeZone:'Europe/Rome'}) : '' }}</small>
                        </article>
                    </section>
                    <template v-if="calendarDayEvents.length">
                        <div v-for="event in calendarDayEvents" :key="event.id" class="tris-focus-day-event" :class="'tone-'+eventTone(event)">
                            <button type="button" class="tris-focus-detail-event tris-focus-event-toggle" :aria-expanded="!!openDayEvents[event.id]" @click="openDayEvents={...openDayEvents,[event.id]:!openDayEvents[event.id]}">
                                <span class="tris-focus-detail-icon tris-focus-shared-icon" :data-event-icon="eventIcon(event)" v-html="iconTemplates[eventIcon(event)]||iconTemplates.calendar" aria-hidden="true"></span>
                                <span class="tris-focus-detail-body">
                                    <span class="tris-focus-event-title">{{ event.title }}</span>
                                </span>
                                <svg class="tris-focus-event-arrow" :class="{opened:openDayEvents[event.id]}" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m6 9 6 6 6-6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                <time v-if="event.time">{{ event.time }}</time>
                            </button>
                            <div v-if="openDayEvents[event.id]" class="tris-focus-event-expanded">
                                <small>{{ event.label||eventLabels[event.type]||'Событие' }}<template v-if="event.status"> · {{ event.status==='pending'?'Ожидает решения':'Согласовано' }}</template><template v-if="event.start!==event.end"> · {{ dateRange(event) }}</template></small>
                                <span v-if="event.description" class="tris-focus-detail-reason">{{ event.description }}</span>
                                <a v-if="event.type==='personal_work'&&snapshot?.focus?.work_week_url" :href="snapshot.focus.work_week_url" class="text-blue-600" @click="go($event,snapshot.focus.work_week_url)">Изменить график</a>
                            </div>
                        </div>
                    </template>
                </template>
            </template>
            <template v-if="!monthOpen || (personalContext && scope==='mine' && calendarLayers.tasks)">
                <div v-if="(expanded?currentPlanner:snapshot?.focus)?.shift_assignment" class="tris-focus-shift-assignment">
                    <span>{{ (expanded?currentPlanner:snapshot?.focus).shift_assignment.title }}<template v-if="(expanded?currentPlanner:snapshot?.focus).shift_assignment.districts.length"> · {{ (expanded?currentPlanner:snapshot?.focus).shift_assignment.districts.join(', ') }}</template></span>
                    <small v-if="(expanded?currentPlanner:snapshot?.focus).shift_assignment.note">{{ (expanded?currentPlanner:snapshot?.focus).shift_assignment.note }}</small>
                </div>
                <p v-if="taskError" class="tris-focus-empty" role="alert">{{ taskError }}</p>
                    <template v-if="expanded ? !currentPlanner : !snapshot?.focus">
                        <span v-if="phase==='loading' || phase==='ready'" class="sr-only" role="status">Загрузка задач</span>
                        <p v-else class="tris-focus-empty" role="status">{{ phase==='offline'?'Нет сети':phase==='unavailable'?'Задачи недоступны':'Не удалось загрузить задачи' }}</p>
                    </template>
                    <p v-else-if="(monthOpen || !liveToday) && !visibleTasks.length && (!monthOpen || !calendarDayEvents.length)" class="tris-focus-empty">На этот день нет задач.</p>
                    <TransitionGroup name="planner-row" :css="!panelResizing && !calendarLevelSettling && !timelineMoving && !monthRecentering && !monthSettling && dragTop===null" tag="div" class="tris-focus-task-list">
                    <div v-for="task in plannerRows" :key="task.id" :class="task.plannerSeparator?'tris-focus-overdue-section':['tris-focus-task-swipe',{'is-swiping':taskSwipe?.id===task.id}]" :data-planner-task="task.plannerSeparator?undefined:task.id">
                        <button v-if="task.plannerSeparator" type="button" class="tris-focus-overdue-toggle" :aria-expanded="overdueOpen" @click="overdueOpen=!overdueOpen">
                            <span>Просрочено · {{ liveGroups.overdue.length }}</span><svg :class="{opened:overdueOpen}" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m6 9 6 6 6-6" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </button>
                        <template v-else>
                        <div v-if="taskSwipe?.id===task.id && taskSwipe.offset!==0" class="tris-focus-swipe-feedback" :class="{ready:Math.abs(taskSwipe.offset)>=72,'is-left':taskSwipe.offset<0}" aria-hidden="true"><span class="tris-focus-shared-icon" v-html="taskSwipe.offset<0 ? (iconTemplates.request || iconTemplates.task) : (task.done ? (iconTemplates['task_'+task.kind] || iconTemplates.request) : iconTemplates.task)"></span><span>{{ taskSwipe.offset<0 ? 'Чат' : task.skip_url ? (task.daily_state==='skipped'?'Вернуть':'Пропустить') : task.done ? 'Вернуть' : 'Готово' }}</span></div>
                        <a v-if="task.kind==='onboarding'" class="tris-focus-task tris-focus-onboarding-link" :data-task-tone="plannerTaskIconTone(task.kind)" :href="task.url || '/home?guide=1'" :aria-label="task.title" data-tris-guide-launch>
                            <span class="tris-focus-task-mark"><span class="tris-focus-shared-icon" aria-hidden="true" v-html="iconTemplates['task_'+task.kind] || iconTemplates.request"></span></span>
                            <span class="tris-focus-task-copy"><span class="tris-focus-task-title">{{ plannerTaskTitle(task) }}</span></span>
                        </a>
                        <div v-else class="tris-focus-task" :data-task-tone="plannerTaskIconTone(task.kind)" :class="{done:task.done||task.archived,overdue:taskOverdue(task),current:taskIsActive(task),'is-live-overdue':isLiveOverdue(task)}" :style="taskSwipe?.id===task.id?{transform:'translateX('+taskSwipe.offset+'px)'}:undefined">
                        <component v-if="['shift_plan','shift_close','control_recommendations'].includes(task.kind)" :is="opensTaskDetails(task)?'button':task.url?'a':'span'" class="tris-focus-task-mark" :type="opensTaskDetails(task)?'button':undefined" :href="opensTaskDetails(task)?undefined:task.url||undefined" :aria-label="task.title" @click="openTask($event,task)">
                            <span class="tris-focus-shared-icon" aria-hidden="true" v-html="task.done ? (iconTemplates.task || iconTemplates.control) : (iconTemplates['task_'+(task.kind || 'general')] || iconTemplates.request)"></span>
                        </component>
                        <button v-else class="tris-focus-task-mark" type="button" :disabled="pendingTask!==null || phase!=='ready' || !task.editable" :aria-pressed="task.done" :aria-label="(task.done?'Снять отметку: ':'Отметить выполненной: ')+task.title" @click="mark(task)">
                            <span class="tris-focus-shared-icon" aria-hidden="true" v-html="task.done ? (iconTemplates.task || iconTemplates.control) : (iconTemplates['task_'+(task.kind || 'general')] || iconTemplates.request)"></span>
                        </button>
                        <component :is="task.subtasks?.length || opensTaskDetails(task) ? 'button' : task.url ? 'a' : 'div'"
                            class="tris-focus-task-copy tris-focus-task-link"
                            :title="plannerTaskContext(task)||undefined"
                            :aria-label="[plannerTaskTitle(task),plannerTaskContext(task)].filter(Boolean).join(' · ')"
                            :type="task.subtasks?.length || opensTaskDetails(task) ? 'button' : undefined"
                            :href="task.subtasks?.length || opensTaskDetails(task) ? undefined : task.url || undefined"
                            :aria-expanded="task.subtasks?.length ? openSubtasks === task.id : undefined"
                            @click="openTaskRow($event, task)">
                            <span class="tris-focus-task-title">{{ plannerTaskTitle(task) }}</span>
                        </component>
                        <component v-if="task.subtasks?.length && (task.url || opensTaskDetails(task))" :is="opensTaskDetails(task)?'button':'a'" :type="opensTaskDetails(task)?'button':undefined" :href="opensTaskDetails(task)?undefined:task.url" @click="openTask($event,task)" class="tris-focus-task-details" :aria-label="'Открыть: '+task.title"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m9 6 6 6-6 6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></component>
                        <time v-if="plannerTaskTime(task)" :title="taskOverdue(task)?'Просрочена':taskIsActive(task)?'Сейчас':undefined">{{ plannerTaskTime(task) }}</time>
                        </div>
                        <div v-if="openSubtasks === task.id && task.subtasks?.length" class="tris-subtasks">
                            <label v-for="row in task.subtasks" :key="row.id" class="flex min-h-11 items-center gap-3 text-[15px]">
                                <input type="checkbox" class="size-5 shrink-0" :checked="row.done"
                                    :disabled="!task.editable || pendingTask !== null || phase !== 'ready'"
                                    @click.prevent="mark(task, row)">
                                <span class="min-w-0 flex-1 break-words" :class="{'line-through opacity-50':row.done}">{{ row.title }}</span>
                                <time v-if="row.time" class="shrink-0 text-[12px] tabular-nums text-[#858585]">{{ row.time }}</time>
                            </label>
                        </div>
                        </template>
                    </div>
                    </TransitionGroup>
            </template>
        </div></div>
        </div>
    </section>
    </div>
    <Teleport v-if="focusMode" to=".tris-app-shell">
        <div v-if="snapshot?.focus" class="tris-focus-task-action-reveal" :class="{'is-visible':expanded && dragTop===null}" :inert="!expanded || dragTop!=null" :aria-hidden="!expanded || dragTop!=null" data-no-page-swipe aria-label="Действия и жесты планера" @pointerdown="beginDockDrag" @pointermove="moveDockDrag" @pointerup="finishDockDrag($event)" @pointercancel="finishDockDrag($event,true)" @lostpointercapture="finishDockDrag($event,true)" @touchstart.passive="dockTouchStart" @touchmove="dockTouchMove" @touchend="dockTouchEnd($event)" @touchcancel="dockTouchEnd($event,true)" @click.capture="suppressPlannerClick">
            <div class="tris-page-actions-inner tris-focus-task-actions">
                <button v-if="monthOpen&&personalContext" type="button" class="tris-focus-dock-icon tris-focus-dock-left" :aria-label="isHours?'Месяц':'Расписание'" :title="isHours?'Месяц':'Расписание'" @click="togglePersonalView">
                    <svg v-if="isHours" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="4" width="18" height="17" rx="3" stroke="currentColor" stroke-width="1.6"/><path d="M3 9h18M8 3v3m8-3v3M9 12v6m6-6v6M6 15h12" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
                    <svg v-else viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="3" stroke="currentColor" stroke-width="1.6"/><path d="M9 3v18M15 3v18M3 9h18M3 15h18" stroke="currentColor" stroke-width="1.2"/><rect x="10" y="10" width="4" height="8" rx="1" fill="currentColor"/></svg>
                </button>
                <button v-else type="button" class="tris-focus-dock-icon tris-focus-dock-back tris-focus-dock-left" :aria-label="monthOpen?'Назад к неделе':weekOpen?'Свернуть неделю':'Назад на главную'" title="Назад" @click="backPlanner">
                    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M19 12H5m7-7-7 7 7 7" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </button>
                <a v-if="taskCreateUrl && (!monthOpen || personalContext)" class="tris-action-primary tris-focus-create-task" :href="taskCreateUrl" aria-label="Создать задачу" title="Создать задачу" @click="go($event,taskCreateUrl)">
                    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                </a>
                <button v-if="monthOpen" type="button" class="tris-focus-dock-icon tris-focus-dock-right" :aria-expanded="calendarFiltersOpen" aria-controls="tris-sheet-plannerFilters" aria-haspopup="dialog" aria-label="Фильтры календаря" title="Фильтры календаря" @click="openCalendarFilters">
                    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7h16M7 12h10M10 17h4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
                </button>
            </div>
        </div>
        <div v-if="undoNotice" class="tris-focus-undo" role="status"><span>{{ undoNotice.message }}</span><button type="button" :disabled="pendingTask!==null||phase!=='ready'" @click="undoPlannerAction">Отменить</button></div>
        <dialog ref="taskDetailSheet" class="tris-mobile-bottom-sheet tris-focus-task-detail-sheet" data-sheet-native-scroll :aria-label="taskDetail?.kind==='control_recommendations'?'Рекомендации':'Задача'" @tris-sheet-before-close="beforeRecommendationClose">
            <div class="flex h-8 touch-none cursor-grab items-center justify-center select-none" data-sheet-handle aria-hidden="true"><div class="h-1 w-9 rounded-full bg-[#D0D0D0]"></div></div>
            <div class="tris-sheet-panel flex max-h-[85dvh] flex-col">
                <div class="shrink-0 px-5 pb-3">
                    <div class="flex items-center justify-between gap-3">
                        <h2 class="text-[24px] font-semibold leading-[1.2] tracking-[-0.035em]">{{ taskDetail?.kind==='control_recommendations'?'Рекомендации':'Задача' }}</h2>
                        <button v-if="taskDetail?.kind!=='control_recommendations'" type="button" class="text-[#777] p-2" data-sheet-close aria-label="Закрыть">×</button>
                    </div>
                </div>
                <div v-if="taskDetail?.kind==='control_recommendations'" data-sheet-scroll class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 pb-[max(20px,env(safe-area-inset-bottom))]">
                    <template v-if="editingRecommendation">
                        <div class="mb-3 flex flex-wrap items-center gap-x-3 gap-y-1 text-[13px] text-[#777]">
                            <a v-if="editingRecommendation.profile_url" :href="editingRecommendation.profile_url" class="font-medium text-[#2A1F1A]" @click.prevent="openRecommendationLink(editingRecommendation.profile_url)">{{ editingRecommendation.employee }} ›</a>
                            <span v-else>{{ editingRecommendation.employee }}</span>
                            <a :href="editingRecommendation.result_url" @click.prevent="openRecommendationLink(editingRecommendation.result_url)">{{ editingRecommendation.apartment }} · {{ editingRecommendation.date }} ›</a>
                        </div>
                        <RecommendationTextField :key="editingRecommendation.id" v-model="recommendationBody" :disabled="recommendationPublishing"
                            placeholder="Написать рекомендации…" @change="queueRecommendationSave">
                            <template #media v-if="recommendationMedia.length || recommendationUploading">
                                <div v-for="media in recommendationMedia" :key="media.id" class="relative min-w-0 overflow-hidden rounded-xl bg-[#F5F5F5]">
                                    <video v-if="media.mime.startsWith('video/')" :src="media.url" controls playsinline preload="metadata" class="aspect-square w-full object-contain"></video>
                                    <a v-else :href="media.url" target="_blank" rel="noopener"><img :src="media.url" :alt="media.name" class="aspect-square w-full object-cover"></a>
                                    <button v-if="!media.published" type="button" :disabled="recommendationUploading||recommendationPublishing" class="absolute right-1.5 top-1.5 grid size-8 place-items-center rounded-full bg-black/45 text-white" aria-label="Удалить вложение" @click="removeRecommendationMedia(media)"><svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
                                </div>
                                <div v-if="recommendationUploading" class="grid aspect-square place-items-center rounded-xl bg-[#E4E4E4]">
                                    <span class="grid size-10 place-items-center rounded-full bg-black/50 text-[11px] font-medium tabular-nums text-white" role="status" :aria-label="'Загрузка '+recommendationUploadProgress+'%'">{{ recommendationUploadProgress }}%</span>
                                </div>
                            </template>
                            <RecommendationMediaPicker :count="recommendationMedia.length" :disabled="recommendationUploading||recommendationPublishing||recommendationMediaLoading" @select="addRecommendationMedia" />
                        </RecommendationTextField>
                        <p v-if="recommendationError" role="alert" class="mt-2 text-[13px] text-[#C53B32]">{{ recommendationError }} <button v-if="recommendationDirty" type="button" class="underline" @click="flushRecommendation">Повторить</button></p>
                    </template>
                    <template v-else>
                        <button v-for="item in recommendationEntries" :key="item.id" type="button" class="flex min-h-16 w-full items-center gap-3 border-b border-dashed border-[#DDD] py-3 text-left" @click="chooseRecommendation(item)">
                            <span class="grid size-10 shrink-0 place-items-center overflow-hidden rounded-full bg-[#F5F5F5] text-[#777]"><img v-if="item.avatar" :src="item.avatar" alt="" class="size-full object-cover"><span v-else>{{ item.employee.slice(0,1) }}</span></span>
                            <span class="min-w-0 flex-1"><strong class="block text-[15px]">{{ item.employee }}</strong><small class="block text-[12px] text-[#777]">{{ item.apartment }} · {{ item.date }}</small><small class="block text-[12px] text-[#417850]">{{ item.body?'Продолжить заполнение':'Добавить рекомендации' }}</small></span>
                            <svg class="size-4 shrink-0 text-[#999]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
                        </button>
                        <p v-if="!recommendationEntries.length" class="py-4 text-[14px] text-[#777]">Все рекомендации заполнены.</p>
                    </template>
                </div>
                <div v-if="taskDetail?.kind==='control_recommendations' && editingRecommendation" class="shrink-0 flex items-center justify-between gap-2 px-5 pt-2 pb-[max(16px,env(safe-area-inset-bottom))]">
                    <button v-if="editingRecommendation" type="button" aria-label="Назад" class="grid size-[50px] place-items-center rounded-full bg-[#F5F5F5]" :disabled="recommendationUploading||recommendationPublishing" @click="backToRecommendations"><svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m12 5-7 7 7 7M5 12h14"/></svg></button>

                    <button v-if="editingRecommendation" type="button"  :disabled="recommendationPublishing||recommendationUploading||!recommendationBody.trim()" class="tris-action-primary" @click="saveRecommendation(true)">{{ recommendationPublishing?'Отправляем…':'Отправить' }}</button>
                </div>
                <div v-if="taskDetail && taskDetail.kind!=='control_recommendations'" data-sheet-scroll class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 pb-[max(20px,env(safe-area-inset-bottom))]">
                    <div class="tris-task-detail-title"><span class="tris-focus-shared-icon" aria-hidden="true" v-html="iconTemplates['task_'+taskDetail.kind] || iconTemplates.request"></span><strong>{{ plannerTaskTitle(taskDetail) }}</strong></div>
                    <a v-if="taskDetail.editable && taskDetail.detail_sheet && taskDetail.url" class="block py-3 text-[15px] text-blue-600"
                        :href="taskDetail.url" @click="go($event, taskDetail.url)">Редактировать задачу</a>
                    <a v-if="taskDetail.kind==='tea' && taskDetail.map_url" class="block py-3 text-[15px] text-blue-600" :href="taskDetail.map_url" target="_blank" rel="noopener noreferrer">Открыть на карте</a>
                    <p v-if="taskDetail.subtitle && !plannerTaskTitle(taskDetail).toLocaleLowerCase('ru').includes(taskDetail.subtitle.toLocaleLowerCase('ru'))" class="tris-task-detail-description">{{ taskDetail.subtitle }}</p>
                    <p v-if="taskDetail.description" class="tris-task-detail-description">{{ taskDetail.description }}</p>
                    <div v-if="taskDetail.partners?.length" class="tris-task-detail-meta"><span>Вместе с</span><span>{{ taskDetail.partners.join(', ') }}</span></div>
                    <div v-if="taskDetail.starts_at" class="tris-task-detail-meta"><span>Начало</span><span>{{ formatTaskDate(taskDetail.starts_at) }}</span></div>
                    <div v-if="taskDetail.deadline_at" class="tris-task-detail-meta"><span>Срок</span><span>{{ formatTaskDate(taskDetail.deadline_at, taskDetail.deadline_has_time!==false) }}</span></div>
                    <div v-if="taskDetail.duration_minutes" class="tris-task-detail-meta"><span>Длительность</span><span>{{ taskDetail.duration_minutes }} мин</span></div>
                    <div v-if="taskDetail.recurring" class="tris-task-detail-meta"><span>Повтор</span><span>Повторяющаяся задача</span></div>
                    <div class="tris-task-detail-meta"><span>Статус</span><span>{{ taskDetail.archived?(taskDetail.daily_state==='expired'?'Пропущена по сроку':'Пропущена'):taskDetail.done?'Выполнена':taskOverdue(taskDetail)?'Просрочена':taskIsActive(taskDetail)?'Сейчас':'Не выполнена' }}</span></div>
                </div>
            </div>
        </dialog>
        <dialog ref="calendarFilterSheet" id="tris-sheet-plannerFilters" data-sheet-ref="plannerFilters" class="tris-mobile-bottom-sheet fixed inset-x-0 top-auto bottom-0 mx-auto mb-0 max-h-[85dvh] w-full max-w-[768px] overflow-hidden rounded-t-[28px] bg-white p-0 text-[#171717]" data-sheet-native-scroll aria-label="Фильтры календаря" @close="calendarFilterClosed">
            <div class="flex h-8 touch-none cursor-grab items-center justify-center select-none" data-sheet-handle aria-hidden="true"><div class="h-1 w-9 rounded-full bg-[#D0D0D0]"></div></div>
            <div class="tris-sheet-panel flex max-h-[85dvh] flex-col">
                <div class="shrink-0 flex items-center justify-between gap-3 px-5 pb-3">
                    <h2 class="text-[24px] font-semibold leading-[1.2] tracking-[-0.035em] text-[#2A1F1A]">Фильтры</h2>
                    <button type="button" data-sheet-close class="tris-calendar-sheet-done">Готово</button>
                </div>
                <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 pb-[max(16px,env(safe-area-inset-bottom))]" data-sheet-scroll>
                    <div v-if="canViewTeam&&!personalContext" class="tris-calendar-person-picker">
                        <button type="button" class="tris-calendar-person-row" :aria-expanded="calendarPersonPickerOpen" @click="calendarPersonPickerOpen=!calendarPersonPickerOpen">
                            <span>{{ selectedCalendarPersonName }}</span><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m9 6 6 6-6 6" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </button>
                        <div v-if="calendarPersonPickerOpen" class="tris-calendar-person-list">
                            <input v-model="calendarPersonSearch" type="search" aria-label="Поиск сотрудника" placeholder="Поиск">
                            <button v-for="person in filteredCalendarPeople" :key="person.id" type="button" :aria-pressed="String(calendarSelection)===String(person.id)" @click="pickCalendar(person.id)"><span>{{ person.name }}</span><svg v-if="String(calendarSelection)===String(person.id)" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m5 12 4 4L19 6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
                            <p v-if="!filteredCalendarPeople.length" class="tris-focus-empty">Ничего не найдено.</p>
                        </div>
                        <a v-if="scope==='employee'&&calendarProjection?.profile_url" class="tris-calendar-profile-link" :href="calendarProjection.profile_url" @click="closeCalendarFilters();go($event,calendarProjection.profile_url)">Открыть профиль</a>
                    </div>
                    <div class="tris-calendar-sheet-layers" role="group" aria-label="Слои календаря">
                        <button v-for="layer in calendarLayerOptions" :key="layer.key" type="button" class="tris-mobile-press tris-calendar-filter-chip" :aria-pressed="calendarLayers[layer.key]" @click="calendarLayers[layer.key]=!calendarLayers[layer.key]">{{ layer.label }}</button>
                        <button v-if="canViewTeam && !personalContext && scope==='mine'" type="button" class="tris-mobile-press tris-calendar-filter-chip" :aria-pressed="calendarLayers.team" @click="calendarLayers.team=!calendarLayers.team">Загруженность команды</button>
                    </div>
                    <a v-if="personalContext&&scope==='mine'&&snapshot?.focus?.work_week_url" :href="snapshot.focus.work_week_url" class="tris-calendar-profile-link" @click="closeCalendarFilters();go($event,snapshot.focus.work_week_url)">Настроить рабочую неделю</a>
                    <details v-if="scheduleVisible && calendarStatistics" class="tris-calendar-stats-details" aria-label="Статистика графика">
                        <summary>Статистика графика <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m6 9 6 6 6-6" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg></summary>
                        <div class="tris-focus-calendar-stats-period" role="group" aria-label="Период статистики">
                            <button v-for="period in [{key:'month',label:'Месяц'},{key:'quarter',label:'Квартал'},{key:'year',label:'Год'}]" :key="period.key" type="button" :aria-pressed="statsPeriod===period.key" :class="{selected:statsPeriod===period.key}" @click="setStatsPeriod(period.key)">{{ period.label }}</button>
                        </div>
                        <div class="tris-calendar-stat-list">
                            <template v-for="item in calendarStatItems" :key="item.key">
                                <button type="button" class="tris-calendar-stat-line" :aria-expanded="statsFilter===item.key" @click="statsFilter=statsFilter===item.key?null:item.key"><span>{{ item.label }}</span><strong>{{ item.value }}</strong></button>
                                <div v-if="statsFilter===item.key" class="tris-calendar-stat-records">
                                    <p v-if="!calendarStatsHistory.length" class="tris-focus-empty">Записей нет.</p>
                                    <div v-for="entry in calendarStatsHistory" :key="entry.key+':'+entry.date+':'+entry.title" class="tris-focus-calendar-stat-entry">
                                        <time>{{ new Date(entry.date+'T12:00:00').toLocaleDateString('ru-RU',{day:'numeric',month:'short',timeZone:'Europe/Rome'}) }}</time><span>{{ entry.title }}</span>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </details>
                </div>
            </div>
        </dialog>
    </Teleport>
    <Teleport to="body">
        <dialog ref="dayEditor" class="tris-mobile-bottom-sheet tris-focus-sheet" data-sheet-native-scroll aria-label="Изменить день" @tris-sheet-before-close="event=>{if(daySaving)event.preventDefault()}">
            <div class="flex h-8 touch-none cursor-grab items-center justify-center" data-sheet-handle aria-hidden="true"><div class="h-1 w-9 rounded-full bg-[#D0D0D0]"></div></div>
            <form class="tris-focus-sheet-content" @submit.prevent="saveDay">
                <div class="tris-focus-sheet-heading"><strong>{{ selectedLabel }} · {{ calendarPerson?.name }}</strong></div>
                <div class="tris-focus-edit-options">
                    <button type="button" class="choice-planned_work" :aria-pressed="dayState==='planned_work'" :class="{chosen:dayState==='planned_work'}" :disabled="daySaving" @click="dayState='planned_work'">Рабочий день</button>
                    <button type="button" class="choice-regular_day_off" :aria-pressed="dayState==='regular_day_off'" :class="{chosen:dayState==='regular_day_off'}" :disabled="daySaving" @click="dayState='regular_day_off'">Выходной</button>
                    <button type="button" class="choice-approved_absence" :aria-pressed="dayState==='approved_absence'" :class="{chosen:dayState==='approved_absence'}" :disabled="daySaving" @click="dayState='approved_absence'">Отгул</button>
                </div>
                <textarea v-model="dayReason" rows="3" maxlength="500" required :placeholder="dayState==='regular_day_off'?'Причина внепланового выходного':'Причина изменения'" aria-label="Причина изменения (обязательно)" :disabled="daySaving"></textarea>
                <p v-if="dayError" role="alert">{{ dayError }}</p>
                <button type="submit" class="tris-action-primary" :disabled="daySaving||!dayReason.trim()">{{ daySaving?'Сохраняем…':'Сохранить' }}</button>
            </form>
        </dialog>
    </Teleport>
</template>

<style scoped>
.tris-pulse {
    --pulse-muted: var(--tris-secondary, #7a7a7a);
    --pulse-ink: var(--tris-primary, #111);
    font-family: var(--tris-font, sans-serif);
    padding: 28px 24px 30px;
}
.tris-pulse-date { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 24px; }
.tris-pulse-day { display: inline-flex; align-items: flex-start; gap: 6px; font-size: clamp(72px, 23vw, 104px); font-weight: 600; line-height: .84; letter-spacing: -.075em; color: var(--pulse-ink); }
.tris-pulse-mascot-slot { flex: 0 0 10px; height: 10px; margin-top: 9px; border-radius: 50%; background: #ef655c; }
.tris-pulse-date-meta { text-align: right; font-size: 21px; font-weight: 600; line-height: 1.2; letter-spacing: -.035em; color: #B5B5B5; }
.tris-pulse-date-meta span { display: block; text-transform: capitalize; }
.tris-pulse-date-meta span:first-child { color: #858585; font-weight: inherit; }
.tris-pulse-copy { font-size: clamp(23px, 6.2vw, 32px); line-height: 1.29; letter-spacing: -.035em; font-weight: 500; color: var(--pulse-muted); overflow-wrap: anywhere; }
.tris-pulse-accent { color: var(--pulse-ink); font-weight: 600; }
.tris-pulse-copy a { text-decoration: none; border-radius: 4px; transition: color 100ms ease; }
.tris-pulse-copy a:active { color: var(--pulse-muted); }
.tris-pulse-copy a:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; }
.tris-pulse-icon { display: inline-block; width: .85em; height: .85em; vertical-align: -.045em; margin-inline-end: .16em; }
.tris-pulse-changed { animation: pulse-change 240ms ease-out both; }
@keyframes pulse-change { from { opacity: .25; } to { opacity: 1; } }
.tris-pulse-status { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 14px; font-size: 13px; color: var(--pulse-muted); }
.tris-pulse-status button { color: var(--pulse-ink); text-decoration: underline; }
.tris-pulse-skeleton { display: grid; gap: 12px; padding-block: 6px; }
.tris-pulse-skeleton span { height: 19px; background: var(--tris-background, #f5f5f5); border-radius: 6px; }
.tris-pulse-skeleton span:nth-child(2) { width: 88%; }
.tris-pulse-skeleton span:nth-child(3) { width: 54%; }
@media (prefers-reduced-motion: reduce) {
    .tris-pulse-changed { animation: none; }
    .tris-pulse-copy a { transition: none; }
}

.tris-focus-frame {--focus-safe-top:env(safe-area-inset-top,0px);--focus-gutter:clamp(16px,4vw,20px);--focus-date-top:max(clamp(42px,6.7vh,60px),var(--focus-safe-top));--focus-date-bottom:calc(var(--focus-date-top) + 72px + clamp(24px,6vw,32px));--focus-panel-pad:clamp(14px,4vw,20px);--focus-motion:500ms cubic-bezier(.16,.84,.24,1);--focus-open-progress:0;position:relative;height:100%;min-height:0;overflow:hidden;background:var(--tris-background,#F5F5F5);color:var(--tris-text,#2A1F1A);font-family:"Manrope","Akt",sans-serif;font-synthesis:none}
.tris-pulse-mobile {position:absolute;inset:0 0 58%;overflow:auto;overscroll-behavior:contain;padding:var(--focus-date-bottom) var(--focus-gutter) 20px;transition:bottom var(--focus-motion),opacity 260ms ease,filter 320ms ease,transform var(--focus-motion);opacity:calc(1 - var(--focus-open-progress));filter:blur(calc(3px * var(--focus-open-progress)));transform:translateY(calc(-8px * var(--focus-open-progress)));--pulse-ink:#111111;--pulse-muted:#858585;font-family:"Manrope","Akt",sans-serif}
.tris-pulse-mobile .tris-pulse-date {margin-bottom:clamp(24px,6vw,32px);align-items:center}
.tris-focus-shared-date{position:absolute;z-index:3;top:var(--focus-date-top);left:var(--focus-gutter);right:var(--focus-gutter);display:flex;align-items:center;justify-content:space-between;gap:12px;pointer-events:none;isolation:isolate;--pulse-ink:#111;--pulse-muted:#858585}
.tris-focus-shared-date::before{content:"";position:absolute;z-index:0;top:calc(-1 * var(--focus-date-top));left:calc(-1 * var(--focus-gutter));right:calc(-1 * var(--focus-gutter));height:calc(var(--focus-date-top) + clamp(125px,42vw,200px));background-image:url('/images/tris-academy-frost-clear.webp'),url('/images/tris-academy-frost-clear.webp');background-repeat:no-repeat;background-position:left top,right top;background-size:150% auto,150% auto;opacity:1;mix-blend-mode:normal;pointer-events:none}
.tris-focus-shared-date>*{position:relative;z-index:1}

.tris-focus-frame.is-focus-open .tris-focus-shared-date::before{opacity:0}
.tris-focus-shared-date button{pointer-events:auto;background:none;border:0;padding:0;cursor:pointer}
.tris-focus-date-button{font-size:72px;font-weight:700;line-height:.96;letter-spacing:-.055em;font-variant-numeric:lining-nums tabular-nums;align-items:center;gap:6px;color:#111}
.tris-focus-date-group{display:flex;align-items:center;gap:8px;min-width:0;min-height:75px}.tris-focus-digits{display:inline-flex}
@media(prefers-reduced-motion:reduce){.tris-focus-month-grid.is-settling,.tris-focus-month-swipe.is-month-settling{transition:none}}
.tris-focus-digit{display:inline-grid;position:relative;overflow:hidden;height:1.04em;width:.6em;line-height:1.02;place-items:center}
.tris-focus-digit>span{display:block;grid-area:1/1}
.focus-digit-enter-active,.focus-digit-leave-active{transition:transform 420ms cubic-bezier(.22,.75,.22,1),opacity 260ms ease,filter 260ms ease}
.tris-focus-weekday-motion{display:block;overflow:hidden}.tris-focus-weekday-motion>span{display:block}
.focus-digit-enter-from{transform:translateY(90%);opacity:0;filter:blur(2px)}
.focus-digit-leave-to{transform:translateY(-90%);opacity:0;filter:blur(2px)}
.backward .focus-digit-enter-from{transform:translateY(-90%)}
.backward .focus-digit-leave-to{transform:translateY(90%)}
.tris-focus-date-meta-button{font-size:clamp(18px,4.8vw,24px);line-height:1.35;font-weight:500;letter-spacing:-.035em;text-align:right}
.tris-focus-date-meta-button span:first-child{color:#444}
.tris-focus-date-meta-button span:last-child{color:#858585}
.tris-focus-shared-date .tris-pulse-mascot-slot {display:none}
.tris-pulse-mobile .tris-pulse-date-meta {font-size:21px;line-height:1.2;font-weight:600;letter-spacing:-.035em}
.tris-pulse-mobile .tris-pulse-date-meta span:first-child{color:#858585}
.tris-pulse-mobile .tris-pulse-copy{font-size:clamp(26px,7.2vw,36px);line-height:1.25;letter-spacing:-.045em;font-weight:400;overflow-wrap:anywhere}
.tris-pulse-mobile{scrollbar-width:none}
.tris-pulse-content{min-width:0}
.tris-pulse-mobile .tris-pulse-accent {font-weight:500}
.tris-pulse-mobile .tris-pulse-name {white-space:nowrap}
.tris-pulse-avatar {position:relative;display:inline-block;width:1em;height:1em;overflow:hidden;border-radius:50%;vertical-align:-.12em;margin-inline:0 .12em;background:#E4E4E4;color:#777;font-weight:600}.tris-pulse-avatar-photo>span{font-size:.58em}.tris-pulse-avatar img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}
.tris-focus-panel {position:absolute;inset:48% 0 0;display:flex;flex-direction:column;min-height:0;background:white;border-radius:clamp(36px,10vw,50px) clamp(36px,10vw,50px) 0 0;overflow:hidden;transition:top 250ms cubic-bezier(.22,.61,.36,1)}
.tris-focus-panel.is-dragging {transition:none}
.tris-focus-frame:has(.is-dragging) .tris-pulse-mobile {transition:none}
.tris-focus-panel-header {position:relative;display:flex;align-items:center;flex:none;touch-action:none;padding:clamp(14px,4vw,20px) var(--focus-gutter) 4px;user-select:none;min-height:48px}
.tris-focus-handle {position:absolute;right:8px;top:0;width:44px;height:44px;display:grid;place-items:center;background:transparent;border:0;cursor:pointer;color:#858585;touch-action:none}
.tris-focus-handle svg {width:18px;height:18px}.tris-focus-handle:has(svg) span{display:none}
.tris-focus-handle span {width:20px;height:3px;background:#D8D8D8;border-radius:999px}
.tris-focus-tabs {display:flex;gap:20px;align-items:center}
.tris-focus-tabs button {padding:8px 0;border:0;background:none;color:#858585;font-size:clamp(14px,3.6vw,18px);font-weight:500;line-height:1.3;cursor:pointer;letter-spacing:-.025em}
.tris-focus-tabs button.active {color:#161616;text-decoration:underline;text-underline-offset:4px;text-decoration-thickness:1px}
.tris-focus-scroll{min-height:0;flex:1;overflow:auto;overscroll-behavior:contain;scrollbar-width:none;padding-bottom:calc(68px + var(--tris-dock-bottom,40px));scroll-padding-bottom:calc(68px + var(--tris-dock-bottom,40px))}
.tris-focus-panel-content{padding:0 var(--focus-gutter)}
.tris-focus-return{margin-left:auto;width:44px;height:40px;display:grid;place-items:center;color:#858585;background:none;border:0;flex:none}
.tris-focus-return svg{width:21px;height:21px}
.tris-focus-period-label{font-size:14px;color:#444;font-weight:500;text-transform:capitalize}
.tris-focus-pending{position:absolute;bottom:4px;right:4px;width:4px;height:4px;background:#2D6494;border-radius:50%}
.tris-focus-task {display:flex;align-items:center;gap:10px;min-height:68px;border-bottom:1px dashed #D9D9D9;font-size:19px;font-weight:500;color:#111}
.tris-focus-task-mark {flex:0 0 26px;width:26px;height:44px;display:grid;place-items:center;background:none;border:0;color:#262626;cursor:pointer}
.tris-focus-shared-icon {display:inline-grid;place-items:center;vertical-align:-.15em;color:inherit}.tris-focus-shared-icon :deep(svg){width:100%;height:100%;display:block}.tris-focus-task-mark .tris-focus-shared-icon{width:22px;height:22px}.tris-pulse-mobile .tris-focus-shared-icon{width:.9em;height:.9em}
/* Inline Pulse artwork is sized to the text, not the smaller Planner icons.
   Preserve the original two-tone SVGs and their intrinsic proportions. */
.tris-pulse-mobile .tris-pulse-copy .tris-pulse-icon{width:1.1em;height:1.1em;vertical-align:-.18em;margin-inline-end:.12em}
.tris-pulse-mobile .tris-pulse-copy .tris-pulse-avatar{width:1.1em;height:1.1em;vertical-align:-.18em}
.tris-focus-daily-skip {flex:none;min-height:44px;padding:0 6px;font-size:12px;color:#777;background:transparent;border:0;cursor:pointer}
.tris-focus-daily-skip:disabled {opacity:.5}
.tris-focus-task-mark:disabled {opacity:.6}
.tris-focus-task.overdue .tris-focus-task-mark {color:#C53B32}
.tris-focus-task.done .tris-focus-task-mark {color:#858585}
.tris-focus-task-title {min-width:0;flex:1;text-decoration:none;color:inherit;overflow-wrap:anywhere}
.tris-focus-task.done .tris-focus-task-title {color:#A5A5A5;text-decoration:none}
.tris-focus-task.done .tris-focus-task-mark {color:#A5A5A5}
.tris-focus-task time {flex:none;margin-inline-start:auto;max-width:42%;text-align:right;font-size:14px;line-height:20px;font-variant-numeric:tabular-nums;color:#858585;font-weight:400}
.tris-focus-task.has-context{align-items:flex-start}
.tris-focus-task.has-context>.tris-focus-task-mark{align-self:center;margin-block:0;padding:0}
.tris-focus-task.has-context>time{margin-top:12px}
.tris-focus-task.is-live-overdue .tris-focus-task-title{color:#777}
.tris-focus-overdue-section{padding-inline:var(--focus-gutter)}
.tris-focus-overdue-toggle{display:flex;width:100%;align-items:center;justify-content:space-between;min-height:44px;background:none;border:0;color:#858585;font-size:14px;text-align:left;padding:8px 0}
.tris-focus-overdue-toggle svg{width:16px;height:16px;transition:transform 150ms ease}
.tris-focus-overdue-toggle svg.opened{transform:rotate(180deg)}
.tris-focus-empty {font-size:14px;color:#858585;padding:18px 0}
.tris-focus-month {margin:12px 0;font-size:16px;text-transform:capitalize}
.tris-focus-calendar {display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:4px}
.tris-focus-calendar a,.tris-focus-weekday {position:relative;display:grid;place-items:center;min-width:0;aspect-ratio:1;border-radius:12px;font-size:14px;text-decoration:none;color:#2A1F1A;background:#F4F4F4}
.tris-focus-weekday {background:none;color:#858585;font-size:11px;aspect-ratio:auto}
.tris-focus-calendar .planned_work {background:#E7F6EC}
.tris-focus-calendar .regular_day_off {background:#FCE8E8}
.tris-focus-calendar .approved_absence {background:#FFF2CC}
.tris-focus-calendar .current {outline:1px solid #2A1F1A;outline-offset:-1px}
.tris-focus-calendar i {position:absolute;bottom:4px;width:4px;height:4px;border-radius:50%;background:#3489EC}
.tris-focus-calendar-link {display:block;text-align:center;font-size:13px;color:#555;padding:16px 0;text-decoration:underline}
@media (prefers-reduced-motion:reduce) {.tris-focus-panel,.tris-pulse-mobile {transition:none}}

.tris-focus-date-clickable{cursor:pointer}
.tris-focus-panel{transition:top var(--focus-motion),border-radius var(--focus-motion)}
.tris-focus-panel.is-expanded{border-radius:0}
.tris-focus-panel-header{padding-top:calc(2px + (var(--focus-date-bottom) - 2px) * var(--focus-open-progress));transition:padding-top var(--focus-motion)}
.tris-focus-calendar-reveal{display:grid;grid-template-rows:0fr;opacity:0;flex:none;transition:grid-template-rows var(--focus-motion),opacity 240ms ease;min-height:0;overflow:hidden}
.tris-focus-calendar-reveal.is-open{grid-template-rows:1fr;opacity:1}
.tris-focus-calendar-reveal>.tris-focus-planner-calendar{min-height:0;max-height:none;overflow:hidden;padding-bottom:0}
.tris-focus-calendar-reveal.is-open>.tris-focus-planner-calendar{padding-bottom:10px}
.tris-focus-frame.is-focus-dragging .tris-focus-panel-header,.tris-focus-frame.is-focus-dragging .tris-pulse-mobile{transition:none}
.tris-focus-open{width:100%;height:40px;display:flex;align-items:center;justify-content:space-between;border:0;background:none;color:#777;font-size:14px;font-weight:500}
.tris-focus-open .tris-focus-shared-icon{width:23px;height:23px}
.tris-focus-planner-head{display:flex;align-items:center;gap:12px;width:100%}
.tris-focus-back{flex:none;width:42px;height:42px;border-radius:50%;background:#F2F2F2;color:#2A1F1A;display:grid;place-items:center}
.tris-focus-back svg{width:22px;height:22px}
.tris-focus-date-title{display:flex;align-items:center;gap:6px;font-size:48px;font-weight:700;line-height:1;letter-spacing:-.055em;text-transform:capitalize;background:none}
.tris-focus-date-title i{width:10px;height:10px;background:#ef655c;border-radius:50%}
.tris-focus-month-toggle{margin-left:auto;text-align:right;font-size:16px;font-weight:500;line-height:1.2;background:none;color:#2A1F1A}
.tris-focus-month-toggle span{color:#858585;font-size:14px}
.tris-focus-planner-calendar{padding:0 var(--focus-gutter) 10px;flex:none;min-width:0}
.tris-focus-context{display:flex;align-items:center;gap:18px;flex-wrap:wrap;margin:6px 0 12px}
.tris-focus-context button{background:none;color:#858585;padding:8px 0;font-size:14px;font-weight:500;letter-spacing:-.02em}
.tris-focus-context button[aria-pressed=true]{color:#111;text-decoration:underline;text-decoration-thickness:1px;text-underline-offset:5px}
.tris-focus-person-name{max-width:100%;overflow-wrap:anywhere}
.tris-focus-week-nav{display:flex;align-items:center;justify-content:space-between;color:#777;font-size:13px}
.tris-focus-week-nav button{background:none;min-height:36px;padding:0 6px}
.tris-focus-week-nav button:first-child,.tris-focus-week-nav button:last-child{font-size:24px;min-width:36px}
.tris-focus-date-grid{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:4px}
.tris-focus-date-grid button{min-height:44px;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;border-radius:12px;background:none;font-size:18px;color:#777;position:relative;border:1px solid transparent}
.tris-focus-date-grid.is-month button{min-height:44px}
.tris-focus-event-count{position:absolute;top:2px;right:4px;font-size:9px;font-weight:600;color:#777}
.tris-focus-event{display:flex;align-items:center;gap:8px;min-height:49px;border-bottom:1px dashed #D9D9D9;font-size:14px;color:#111}
.tris-focus-event>span:nth-child(2){flex:1;min-width:0;overflow-wrap:anywhere}
.tris-focus-event small{font-size:10px;color:#858585;text-align:right;max-width:35%}
.tris-focus-event-dot{width:9px;height:9px;border-radius:50%;flex:none;background:#CFE8FF}
.tris-focus-event-dot.event-finance{background:#8FDCAB}.tris-focus-event-dot.event-holiday{background:#F3B8B8}.tris-focus-event-dot.event-peak{background:#E4CF6F}.tris-focus-event-dot.event-strike{background:#F4C9A8}
.tris-focus-date-grid button[aria-current=date]{font-weight:700;color:#111}
.tris-focus-date-grid button.selected{color:#111;border-color:#CBCBCB;font-weight:650;background:#F5F5F5}
.tris-focus-date-grid.is-month button.planned_work{background:#E7F6EC;color:#27683C}
.tris-focus-date-grid.is-month button.regular_day_off{background:#FCE8E8;color:#A72B2B}
.tris-focus-date-grid.is-month button.approved_absence{background:#FFF2CC;color:#805B00}
.tris-focus-date-grid.is-month button.no_work,.tris-focus-date-grid.is-month button.unknown_schedule{background:#F1F2F4;color:#666B73}
.tris-focus-date-grid.is-month button.selected{border-color:#222}
.tris-focus-date-grid.is-month button i{display:none}
.tris-focus-date-grid button.outside{opacity:.4}
.tris-focus-date-grid button small{font-size:10px;color:#858585}
.tris-focus-date-grid button i{width:5px;height:5px;border-radius:50%;background:#BBB}
.tris-focus-date-grid button i.planned_work{background:#86B692}.tris-focus-date-grid button i.regular_day_off{background:#E88D8D}.tris-focus-date-grid button i.approved_absence{background:#F2CD63}
.tris-focus-day-status{display:flex;align-items:center;gap:8px;padding:12px 0;border-bottom:1px dashed #E6E6E6;font-size:14px;color:#777}
.tris-focus-day-status .tris-focus-shared-icon{width:22px;height:22px;flex:none}
.tris-focus-day-status{width:100%;min-height:44px;text-align:left;background:transparent;border:0;border-bottom:1px dashed #E6E6E6}
.tris-focus-day-label{flex:1;min-width:0}
.tris-focus-day-status.is-editable{cursor:pointer;color:#222;font-family:inherit;font-weight:500;touch-action:manipulation}
.tris-focus-day-status.is-editable:focus-visible{outline:2px solid currentColor;outline-offset:2px}
.tris-focus-day-chevron{width:16px;height:16px;color:#999;flex:none}
.tris-focus-person-search{width:100%;border:0;background:#F5F5F5;border-radius:999px;padding:12px 16px;margin:12px 0;font-size:14px}
.tris-focus-person{width:100%;display:flex;align-items:center;gap:10px;min-height:58px;text-align:left;border-bottom:1px dashed #E6E6E6;background:none;font-size:15px}
.tris-focus-person small{font-size:11px;color:#858585;max-width:42%;text-align:right}
.tris-focus-person-avatar{position:relative;overflow:hidden;display:grid;place-items:center;flex:none;width:36px;height:36px;border-radius:50%;background:#E4E4E4;color:#777}
.tris-focus-person-avatar img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}
@media(prefers-reduced-motion:reduce){.tris-focus-panel,.tris-pulse-mobile,.tris-focus-panel-header,.tris-focus-calendar-reveal,.focus-digit-enter-active,.focus-digit-leave-active{transition:none}.tris-pulse-mobile{filter:none;transform:none}}

.tris-focus-month-meta{pointer-events:auto;text-align:right;display:flex;flex-direction:column;align-items:flex-end;gap:0;color:#B5B5B5;font-size:21px;font-weight:600;line-height:1.2;letter-spacing:-.035em;text-transform:capitalize}
.tris-focus-month-choice{display:flex;align-items:center;gap:5px}
.tris-focus-month-choice>button:not(.tris-focus-month-name){width:28px;min-height:36px;font-size:26px;color:#888}
.tris-focus-month-name{overflow:hidden;touch-action:none;font-family:inherit;font-size:inherit;font-weight:inherit;letter-spacing:inherit;color:#858585;line-height:inherit;text-transform:capitalize}
.tris-focus-month-name span{display:block}
.tris-focus-tabs{gap:clamp(12px,3.8vw,20px);min-width:0;overflow:auto;scrollbar-width:none;white-space:nowrap;flex:1}
.tris-focus-tabs button{font-size:clamp(12px,3.45vw,16px);flex:none}
.tris-focus-return{width:30px}
.tris-focus-filters{display:flex;gap:16px;overflow-x:auto;scrollbar-width:none;white-space:nowrap;margin:5px 0 12px}
.tris-focus-filters button{flex:none;padding:7px 0;font-size:12px;color:#929292;background:none;border:0}
.tris-focus-filters button[aria-pressed=true]{color:#111;font-weight:650}
.tris-focus-weekdays{margin-bottom:5px}
.tris-focus-week{display:grid;gap:3px;margin-bottom:8px}
.tris-focus-date-grid.is-month button{min-height:39px;height:clamp(38px,10vw,44px);border-radius:8px;font-size:15px;color:#222;background:#fff}
.tris-focus-date-grid.is-month button.good,.tris-focus-date-grid.is-month button.planned_work{background:#E3F0E5;color:#417850}
.tris-focus-date-grid.is-month button.not-completed.planned_work,.tris-focus-date-grid.is-month button.not-completed.good{background:#fff;color:#222}
.tris-focus-date-grid.is-month button.warning{background:#F8EDCF;color:#94701F}
.tris-focus-date-grid.is-month button.critical{background:#F8DEDE;color:#A83C3C}
.tris-focus-date-grid.is-month button.approved_absence{background:#FFF2CC;color:#805B00}
.tris-focus-date-grid.is-month button.regular_day_off{background:#FCE8E8;color:#A72B2B}
.tris-focus-date-grid.is-month button.unknown,.tris-focus-date-grid.is-month button.unknown_schedule,.tris-focus-date-grid.is-month button.no_work,.tris-focus-date-grid.is-month button.not_employed{background:#fff;color:#777}
.tris-focus-date-grid.is-month button.outside{opacity:.42}
.tris-focus-date-grid.is-month button.selected{position:relative;border-color:transparent;font-weight:750;box-shadow:none;opacity:1}
.tris-focus-date-grid.is-month button.selected::after{content:'';position:absolute;bottom:3px;left:50%;width:13px;height:2px;border-radius:2px;background:currentColor;transform:translateX(-50%)}
.tris-focus-date-grid.is-month button:focus-visible{outline:2px solid #222;outline-offset:2px}
@media (prefers-reduced-motion:no-preference){.tris-focus-date-grid.is-month button{transition:box-shadow 150ms ease,opacity 150ms ease}}
.tris-focus-track{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:4px}
.tris-focus-bar{height:20px;min-width:0;border:0;border-radius:4px;text-align:left;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;padding:0 5px;font-size:10px;font-weight:600;line-height:20px}
.tone-risk{--event-bg:#F8DEDE;--event-ink:#A83C3C}.tone-attention{--event-bg:#F8EDCF;--event-ink:#94701F}.tone-personal{--event-bg:#EBE2F3;--event-ink:#796098}.tone-work{--event-bg:#DDEAF8;--event-ink:#416D9E}
.tris-focus-bar{background:var(--event-bg);color:var(--event-ink)}
.tris-focus-more-events{color:#858585;font-size:11px;background:none;border:0;padding:4px;text-align:left}
.tris-focus-shift{width:100%;display:flex;align-items:center;gap:12px;text-align:left;padding:14px 0;border-bottom:1px dashed #DDD;background:none;color:#417850}
.tris-focus-shift.critical{color:#A83C3C}.tris-focus-shift.warning{color:#94701F}.tris-focus-shift.unknown{color:#777}
.tris-focus-shift strong{font-size:30px;letter-spacing:-.045em;font-weight:600;line-height:1.05;font-variant-numeric:tabular-nums}
.tris-focus-shift strong small{font-size:19px;color:#AAA}
.tris-focus-shift>span:nth-child(2){flex:1;display:grid;gap:3px;font-size:14px;color:#222}
.tris-focus-shift>span:nth-child(2) small{font-size:11px;color:#777}
.tris-focus-chevron{color:#888;font-size:18px}
.tris-focus-events-heading{display:flex;align-items:center;justify-content:space-between;font-size:15px;font-weight:600;padding:17px 0 6px}
.tris-focus-events-heading small{font-weight:400;color:#888;font-size:12px}
.tris-focus-detail-event{display:flex;gap:11px;align-items:flex-start;padding:12px 0;border-bottom:1px dashed #DDD;color:#111;text-decoration:none}
.tris-focus-detail-icon{flex:0 0 25px;width:25px;height:25px;color:var(--event-ink)}
.tris-focus-detail-body{flex:1;min-width:0;display:grid;gap:3px;font-size:14px;overflow-wrap:anywhere}
.tris-focus-detail-body small,.tris-focus-detail-event time{font-size:11px;color:#858585}
.tris-focus-detail-reason{font-size:13px;color:#555;white-space:pre-wrap}
.tris-focus-regular{display:flex;width:100%;align-items:center;gap:11px;padding:13px 0;text-align:left;background:none;border-bottom:1px dashed #DDD;font-size:14px}
.tris-focus-regular .tris-focus-shared-icon{width:24px;height:24px;color:#796098}
.tris-focus-regular small{margin-left:auto;color:#888}
.tris-focus-regular-list{padding:10px 0 10px 35px;font-size:13px;color:#555;display:grid;gap:8px}
.tris-focus-employee-back{font-size:14px;font-weight:500;color:#444;padding:6px 0 12px;background:none;border:0}

.tris-focus-frame{isolation:isolate}
.tris-focus-month-name{touch-action:manipulation;cursor:pointer}
.tris-focus-month-swipe{touch-action:pan-y;overflow:hidden;outline:none;transition-property:none}
.tris-focus-month-swipe.is-month-settling{transition-property:height;transition-timing-function:cubic-bezier(.16,.84,.24,1)}
.tris-focus-month-grid{position:relative;transition-property:none}
.tris-focus-month-grid.is-settling{transition-property:transform;transition-timing-function:cubic-bezier(.16,.84,.24,1)}
.tris-focus-month-content.is-adjacent-month{position:absolute;top:0;left:var(--month-page-offset);width:100%;pointer-events:none}
.tris-focus-bar{display:flex;align-items:center;gap:3px}
.tris-focus-bar-icon{width:13px;height:13px;flex:none;display:grid;place-items:center}
.tris-focus-bar-icon :deep(svg){display:block;width:100%;height:100%}
.tris-focus-bar-title{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.tris-focus-detail-icon{color:#222}
.tris-focus-regular .tris-focus-shared-icon{color:#222}

.tris-focus-scroll{overflow-y:auto;overflow-x:hidden;touch-action:pan-y;-webkit-overflow-scrolling:touch;overscroll-behavior-y:contain;padding-bottom:20px;scroll-padding-bottom:20px}
.tris-focus-panel-header{touch-action:none;min-height:0;padding-bottom:4px}
.tris-focus-panel-header .tris-focus-handle{position:static;width:100%;height:34px;flex:1;touch-action:none}
.tris-focus-panel-header .tris-focus-handle span{width:36px;height:4px;background:#C8C8C8}
.tris-focus-handle:focus-visible,.tris-focus-tabs button:focus-visible{outline:2px solid currentColor;outline-offset:2px;border-radius:4px}
.tris-focus-tabs{overflow:auto;flex:1;gap:clamp(16px,5.5vw,28px)}
.tris-focus-tabs button{touch-action:manipulation;font-family:var(--tris-planner-heading-font,Manrope,Akt,sans-serif);font-size:var(--tris-planner-heading-size,clamp(16px,4.6vw,19px));line-height:var(--tris-planner-heading-leading,1.3);letter-spacing:var(--tris-planner-heading-tracking,-.025em);font-weight:500;min-height:44px}
.tris-focus-tabs button.active{font-weight:var(--tris-planner-heading-weight,700);text-decoration:none;color:#111}
.tris-focus-return{flex:0 0 34px;width:34px;min-height:44px;touch-action:manipulation}
.tris-focus-month-swipe{touch-action:pan-y}
.tris-focus-month-swipe button{touch-action:pan-y}

.tris-focus-staff-summary{padding:10px 0 0}
.tris-focus-summary-heading,.tris-focus-role-heading{display:flex;align-items:baseline;justify-content:space-between;gap:8px}
.tris-focus-summary-heading{font-size:15px;font-weight:600;margin-bottom:8px}
.tris-focus-summary-heading small{font-size:11px;font-weight:500}
.tris-focus-summary-note{font-size:12px;color:#858585;line-height:1.45;margin:5px 0}
.tris-focus-role-summary{padding:12px 0;border-bottom:1px dashed #DDD}
.tris-focus-role-heading{font-size:16px;font-weight:600;margin-bottom:6px}
.tris-focus-role-heading strong{font-size:21px;font-weight:600;font-variant-numeric:tabular-nums;letter-spacing:-.04em}
.tris-focus-role-heading strong small{font-size:13px;font-weight:400;color:#858585;letter-spacing:0}
.tris-focus-absent-label{font-size:12px;color:#777;margin:8px 0 2px}
.tris-focus-summary-person{width:100%;display:flex;align-items:baseline;justify-content:space-between;gap:10px;min-height:32px;text-align:left;background:none;border:0;padding:5px 0;font-size:13px}
.tris-focus-summary-person span{min-width:0;overflow-wrap:anywhere}
.tris-focus-summary-person small{flex:0 1 50%;font-size:11px;color:#777;text-align:right}
.shift-text-good{color:#417850!important}.shift-text-warning{color:#94701F!important}.shift-text-critical{color:#A83C3C!important}.shift-text-unknown{color:#777!important}.shift-text-personal{color:#796098!important}
.tris-focus-detail-icon{background:none;border-radius:0;padding:0;width:26px;height:26px;flex:0 0 26px;color:var(--event-ink)}
.tris-focus-detail-body small{color:#858585}
/* Retain existing Duoicon shapes and replace only their monochrome layers. */
.tris-focus-detail-icon :deep([fill="#B5B5B5"]){fill:currentColor;opacity:.3}
.tris-focus-detail-icon :deep([fill="#222"]){fill:currentColor}
.tris-focus-detail-icon :deep([stroke="#222"]){stroke:currentColor}
.tris-focus-detail-icon :deep(svg){display:block;width:26px;height:26px}
.tris-focus-regular .tris-focus-shared-icon{color:#796098}
.tris-focus-regular .tris-focus-shared-icon :deep([fill="#B5B5B5"]){fill:currentColor;opacity:.3}
.tris-focus-regular .tris-focus-shared-icon :deep([fill="#222"]){fill:currentColor}
.tris-focus-regular .tris-focus-shared-icon :deep([stroke="#222"]){stroke:currentColor}
.tris-focus-shift-toggle{width:100%;display:flex;align-items:center;text-align:left;gap:12px;padding:12px 0;background:none;border:0;border-bottom:1px dashed #DDD;touch-action:manipulation}
.tris-focus-shift-count{flex:none;font-size:30px;font-weight:600;letter-spacing:-.05em;line-height:1;font-variant-numeric:tabular-nums}
.tris-focus-shift-count small{font-size:19px;color:#999;font-weight:400;letter-spacing:-.03em}
.tris-focus-shift-copy{flex:1;min-width:0;display:grid;gap:3px;font-size:14px;color:#222;font-weight:500}
.tris-focus-shift-copy small{color:#858585;font-size:11px;line-height:1.35;font-weight:400}
.tris-focus-shift-arrow{width:20px;height:20px;flex:none;color:#858585;transition:transform 220ms ease}
.tris-focus-shift-arrow.opened{transform:rotate(180deg)}
.tris-focus-staff-collapse{display:grid;grid-template-rows:0fr;opacity:0;transition:grid-template-rows 260ms cubic-bezier(.22,.61,.36,1),opacity 180ms ease}
.tris-focus-staff-collapse.opened{grid-template-rows:1fr;opacity:1}
.tris-focus-staff-inner{min-height:0;overflow:hidden}
@media(prefers-reduced-motion:reduce){.tris-focus-staff-collapse,.tris-focus-shift-arrow{transition:none}}

/* Birthday decoration is local to Focus and never captures touches. */
.tris-pulse-avatar{overflow:visible;background:none}
.tris-pulse-avatar-photo{position:absolute;inset:0;display:grid;place-items:center;overflow:hidden;border-radius:50%;background:#E4E4E4}
.tris-pulse-party-hat{position:absolute;width:.86em;height:.93em;top:-.72em;left:.24em;transform:rotate(17deg);transform-origin:50% 85%;pointer-events:none;filter:drop-shadow(0 1px 1px #0002)}
.tris-pulse-avatar.is-birthday{margin-inline-end:.12em}

/* Fade only the edges of a genuinely scrollable task list. The header and dock
   remain opaque and interactive. Fade depth follows the remaining scroll. */
.tris-focus-scroll.is-task-list {
    -webkit-mask-image:linear-gradient(to bottom,transparent 0,#000 var(--focus-fade-top,0px),#000 calc(100% - var(--focus-fade-bottom,0px)),transparent 100%);
    mask-image:linear-gradient(to bottom,transparent 0,#000 var(--focus-fade-top,0px),#000 calc(100% - var(--focus-fade-bottom,0px)),transparent 100%);
}

.tris-focus-shift-assignment{display:grid;gap:4px;padding:12px 0;border-bottom:1px dashed #DDD;font-size:14px;font-weight:600;line-height:1.4}
.tris-focus-shift-assignment small{font-size:12px;color:#777;font-weight:400;white-space:pre-wrap}
.tris-focus-task-copy{flex:1;min-width:0;display:grid;align-content:center;gap:2px;padding:10px 0;color:inherit;text-decoration:none;min-height:68px}
.tris-focus-task-link[href]{cursor:pointer}
.tris-focus-onboarding-link{color:inherit;text-decoration:none;cursor:pointer;touch-action:manipulation;}
.tris-focus-task-copy .tris-focus-task-title{font-size:19px;font-weight:600;line-height:1.25;letter-spacing:-.02em}
.tris-focus-task-link:focus-visible,.tris-focus-task-details:focus-visible{outline:2px solid currentColor;outline-offset:3px;border-radius:4px}
.tris-focus-task-details{flex:none;display:grid;place-items:center;width:22px;min-height:44px;color:#999}
.tris-focus-task-details svg{width:16px;height:16px}
/* Timing state belongs to the existing two-tone task icon, not the text. */
.tris-focus-task.current:not(.done):not(.overdue) .tris-focus-task-mark{color:#317AB4;--task-icon-tint:#B5D6EF}
.tris-focus-task.overdue:not(.done) .tris-focus-task-mark{color:#C53B32;--task-icon-tint:#F1BDB8}
.tris-focus-task:is(.current,.overdue):not(.done) .tris-focus-task-mark :deep([fill="#B5B5B5"]){fill:var(--task-icon-tint,#B5B5B5)}
.tris-focus-task:is(.current,.overdue):not(.done) .tris-focus-task-mark :deep([fill="#222"]){fill:currentColor}
.tris-focus-task:is(.current,.overdue):not(.done) .tris-focus-task-mark :deep([stroke="#222"]){stroke:currentColor}
.tris-focus-task-actions{display:flex;flex:none;align-items:center;justify-content:center;padding:0;background:transparent;pointer-events:none}
.tris-focus-create-task{flex:none;display:grid;place-items:center;width:var(--tris-nav-cell,65px);height:var(--tris-nav-height,50px);min-height:var(--tris-nav-height,50px);padding:0;border-radius:999px;background:radial-gradient(ellipse at 50% -22%,#78b3f5 0%,#b9dcfb 58%,#e6f4ff 100%);color:#183c61;text-decoration:none;touch-action:manipulation;pointer-events:auto}
.tris-focus-create-task svg{width:26px;height:26px}
.tris-focus-create-task:active{transform:scale(.94)}
.tris-focus-create-task:focus-visible,.tris-focus-all-calendars:focus-visible{outline:2px solid currentColor;outline-offset:2px}
.tris-focus-all-calendars{display:flex;align-items:center;gap:8px;min-height:44px;padding:8px 0;color:#222;text-decoration:none;font-size:14px;font-weight:500;border-bottom:1px dashed #D9D9D9}
.tris-focus-all-calendars>span:nth-child(2){flex:1}
.tris-focus-all-calendars>svg{width:16px;height:16px;color:#999;flex:none}
/* Reference proportions without changing Academy's existing color palette. */
.tris-focus-frame{--focus-gutter:clamp(22px,6vw,32px);--focus-date-bottom:calc(var(--focus-date-top) + 72px + clamp(24px,6vw,32px));--focus-compact-top:var(--focus-date-top);--focus-calendar-top:calc(var(--focus-compact-top) + 44px)}
.tris-pulse-mobile{padding-bottom:24px}
.tris-pulse-mobile .tris-pulse-copy{font-size:clamp(23px,6.4vw,32px);line-height:1.32;letter-spacing:-.035em;font-weight:500;overflow-wrap:break-word}
.tris-pulse-mobile .tris-pulse-accent{font-weight:650}
.tris-focus-panel{border-radius:34px 34px 0 0;background:#fff;inset:56% 0 0}
.tris-focus-panel-header{align-items:center;gap:0;cursor:grab;padding-top:calc(18px + (var(--focus-date-bottom) - 18px) * var(--focus-open-progress) - (var(--focus-date-bottom) - var(--focus-compact-top)) * var(--focus-calendar-progress,0));min-height:22px}
.tris-focus-panel.is-expanded{border-radius:0}
.tris-focus-panel.is-dragging,.tris-focus-frame.is-focus-dragging .tris-focus-panel-header{transition:none}
.tris-focus-panel-header .tris-focus-tabs{width:100%}
.tris-focus-panel:not(.is-expanded) .tris-focus-scroll{touch-action:none;overflow-y:hidden}
.tris-focus-panel:not(.is-expanded) .tris-focus-task-copy{min-height:68px;padding:10px 0;gap:2px}
.tris-focus-panel:not(.is-expanded) .tris-focus-task{min-height:68px}
.tris-focus-panel:not(.is-expanded) .tris-focus-task-details{display:none}
.tris-focus-panel .tris-focus-tabs{flex:none}
@media(prefers-reduced-motion:reduce){.tris-focus-panel,.tris-focus-panel-header{transition:none}}
.tris-subtasks{padding:0 var(--focus-gutter) 8px calc(var(--focus-gutter) + 44px)}
.tris-focus-task-swipe{position:relative;overflow:hidden;touch-action:pan-y}
.tris-focus-task-swipe .tris-focus-task{position:relative;background:#fff;transition:transform 180ms ease-out}
.tris-focus-task-swipe.is-swiping .tris-focus-task{transition:none}
.tris-focus-swipe-feedback{position:absolute;inset:0;display:flex;align-items:center;justify-content:space-between;padding:0 24px;color:#417850;background:#e7f6ec;font-size:21px;opacity:.65}
.tris-focus-swipe-feedback.ready{opacity:1}
@media(prefers-reduced-motion:reduce){.tris-focus-task-swipe .tris-focus-task{transition:none}}
.tris-focus-panel-header{touch-action:none}
.tris-focus-panel:not(.is-expanded) .tris-focus-scroll{touch-action:none}
.tris-focus-panel.is-expanded .tris-focus-scroll{touch-action:pan-y}
/* Collapsed list owns the gesture; expanded list retains native vertical scroll.
   The non-passive listener claims only horizontal swipes or a downward pull at top. */
.tris-focus-panel:not(.is-expanded) .tris-focus-task-swipe{touch-action:none}
.tris-focus-panel.is-expanded .tris-focus-task-swipe{touch-action:pan-y}
/* With no list overflow there is nothing for the browser to scroll. Keep
   the next upward drag in the planner instead of losing it to native panning. */

.tris-focus-panel.is-dragging .tris-focus-scroll{overflow-anchor:none}
/* Let the swipe travel to the actual viewport edges; keep text aligned
   with the rest of the planner by moving the gutter inside each row. */
.tris-focus-task-swipe{margin-inline:calc(-1 * var(--focus-gutter))}
.tris-focus-task-swipe .tris-focus-task{padding-inline:var(--focus-gutter)}
.tris-focus-swipe-feedback{justify-content:flex-start;gap:8px;padding-inline:var(--focus-gutter);font-size:14px;font-weight:500}
.tris-focus-swipe-feedback.is-left{flex-direction:row-reverse;background:#f0f0f0;color:#555}
.tris-focus-swipe-feedback .tris-focus-shared-icon{width:24px;height:24px}
.tris-focus-tab-reveal{display:grid;grid-template-rows:0fr;min-width:0;width:100%;opacity:0;transform:translateY(5px);transition:grid-template-rows var(--focus-motion),opacity 220ms ease,transform 220ms ease;pointer-events:none}
.tris-focus-tab-reveal>.tris-focus-tabs{min-height:0;overflow:hidden}
.tris-focus-panel.is-expanded .tris-focus-tab-reveal{grid-template-rows:1fr;opacity:1;transform:none;pointer-events:auto}
.tris-focus-frame.is-focus-dragging .tris-focus-tab-reveal{transition:none}
@media(prefers-reduced-motion:reduce){.tris-focus-tab-reveal{transition:none}}
/* The first snapshot uses the opening cascade, not two overlapping entrances. */
.tris-focus-frame.is-focus-entrance .planner-row-enter-active {transition:none}
.tris-focus-frame.is-focus-entrance .planner-row-enter-from {opacity:1;transform:none}
/* Keep the same rows mounted; animate only actual additions/removals. */
.tris-focus-task-list{position:relative}
.planner-row-move{transition:transform 300ms cubic-bezier(.22,.75,.22,1)}
.planner-row-enter-active,.planner-row-leave-active{transition:opacity 220ms ease,transform 260ms cubic-bezier(.22,.75,.22,1)}
.planner-row-enter-from,.planner-row-leave-to{opacity:0;transform:translateY(7px)}
.planner-row-leave-active{position:absolute;inset-inline:0;pointer-events:none}
.tris-focus-panel.is-panel-resizing .planner-row-move,.tris-focus-panel.is-panel-resizing .planner-row-enter-active,.tris-focus-panel.is-panel-resizing .planner-row-leave-active,.tris-focus-panel.is-panel-resizing .tris-focus-task-details{transition:none!important}
.tris-focus-panel.is-panel-resizing .planner-row-enter-from{opacity:1;transform:none}
.tris-focus-task-swipe .tris-focus-task{transition:transform 180ms ease-out,border-color 240ms ease}
.tris-focus-task-swipe.is-swiping .tris-focus-task{transition:none}
.tris-focus-task-copy{transition:none}
.tris-focus-panel:not(.is-expanded) .tris-focus-task-details{display:none}
.tris-focus-task-details{transition:opacity 200ms ease,visibility 200ms}
/* Keep the action in a stable dock-aligned position. Do not animate its height:
   the old grid reveal clipped the pill and resized the list during the gesture. */
/* Float both dock levels above the actual list; keep room for the last row. */
.tris-focus-scroll{
    --focus-dock-reserve:calc(var(--tris-dock-bottom,40px) + var(--tris-nav-height,50px));
    --focus-action-reserve:var(--focus-dock-reserve);
    padding-bottom:calc(28px + var(--focus-action-reserve));
    scroll-padding-bottom:calc(28px + var(--focus-action-reserve));
}
.tris-focus-scroll.has-task-action{
    --focus-action-reserve:calc(var(--focus-dock-reserve) + var(--tris-nav-height,50px) + var(--tris-nav-gap,3px));
}
.tris-focus-scroll.is-task-list{
    -webkit-mask-image:linear-gradient(to bottom,transparent 0,#000 var(--focus-fade-top,0px),#000 max(var(--focus-fade-top,0px),calc(100% - var(--focus-action-reserve) - var(--focus-fade-bottom,0px))),transparent max(var(--focus-fade-top,0px),calc(100% - var(--focus-dock-reserve))),transparent 100%);
    mask-image:linear-gradient(to bottom,transparent 0,#000 var(--focus-fade-top,0px),#000 max(var(--focus-fade-top,0px),calc(100% - var(--focus-action-reserve) - var(--focus-fade-bottom,0px))),transparent max(var(--focus-fade-top,0px),calc(100% - var(--focus-dock-reserve))),transparent 100%);
}
.tris-focus-task-action-reveal{bottom:calc(var(--tris-dock-bottom,40px) + var(--tris-nav-height,50px) + var(--tris-nav-gap,3px));background:transparent;opacity:0;visibility:hidden;transform:translate(-50%,8px);pointer-events:none;transition:opacity 180ms ease,transform 220ms ease,visibility 0s linear 220ms}
.tris-focus-task-action-reveal.is-visible{opacity:1;visibility:visible;transform:translateX(-50%);transition:opacity 180ms ease,transform 220ms ease,visibility 0s}
.tris-focus-task-copy:is(button),.tris-focus-task-details:is(button){background:none;border:0;text-align:left;cursor:pointer}
.tris-focus-task-detail-sheet{position:fixed;inset:auto 0 0;margin:0 auto;width:100%;max-width:768px;max-height:85dvh;border:0;padding:0;color:#171717}
.tris-task-detail-title{display:flex;align-items:center;gap:12px;font-size:19px;line-height:1.35}
.tris-task-detail-title .tris-focus-shared-icon{width:24px;height:24px;flex:none}
.tris-task-detail-description{margin:14px 0 18px;font-size:15px;line-height:1.5;color:#555;white-space:pre-wrap;overflow-wrap:anywhere}
.tris-task-detail-meta{display:flex;justify-content:space-between;gap:12px;padding:12px 0;border-top:1px solid #eee;font-size:14px}
.tris-task-detail-meta>span:first-child{color:#777}
.tris-focus-task-action-reveal:not(.is-visible) .tris-focus-create-task{pointer-events:none}
@media(prefers-reduced-motion:reduce){.planner-row-move,.planner-row-enter-active,.planner-row-leave-active,.tris-focus-task-swipe .tris-focus-task,.tris-focus-task-copy,.tris-focus-task-details,.tris-focus-task-action-reveal{transition:none}}
.tris-focus-all-calendars>.tris-focus-shared-icon{width:20px;height:20px;flex:0 0 20px;min-width:0}
.tris-focus-calendar-wait{min-height:220px;display:grid;place-items:center;color:#888;font-size:13px}
.calendar-ready-enter-active,.calendar-ready-leave-active{transition:opacity 150ms ease}
.calendar-ready-enter-from,.calendar-ready-leave-to{opacity:0}
.tris-focus-planner-calendar>.tris-focus-all-calendars{margin-bottom:12px}
@media(prefers-reduced-motion:reduce){.calendar-ready-enter-active,.calendar-ready-leave-active{transition:none}}
.tris-focus-calendar-field{margin:0 0 12px;border-radius:20px;background:#fff}
.tris-focus-calendar-stats{margin:12px 0 4px;padding:13px;border-radius:22px;background:#F6F6F6;color:#2A1F1A}
.tris-focus-calendar-stats-heading{display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:14px}
.tris-focus-calendar-stats-heading>strong{font-weight:650}
.tris-focus-calendar-stats-period{display:flex;align-items:center;gap:2px;padding:3px;border-radius:999px;background:#fff}
.tris-focus-calendar-stats-period button,.tris-focus-calendar-stats-heading>button{min-height:29px;padding:0 9px;border-radius:999px;background:transparent;color:#777;font-size:12px}
.tris-focus-calendar-stats-period button.selected{background:#E4F0FF;color:#315B9A;font-weight:650}
.tris-focus-calendar-stat-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;margin-top:10px}
.tris-focus-calendar-stat-grid button{display:flex;min-width:0;min-height:50px;align-items:center;gap:9px;padding:7px 10px;border-radius:15px;background:#fff;text-align:left;color:#777}
.tris-focus-calendar-stat-grid button strong{flex:none;font-size:21px;line-height:1;font-weight:650;color:#2A1F1A}
.tris-focus-calendar-stat-grid button span{font-size:12px;line-height:1.2}
.tris-focus-calendar-stat-grid button.selected{background:#E4F0FF;color:#315B9A}
.tris-focus-calendar-stat-grid button.selected strong{color:#315B9A}
.tris-focus-calendar-stat-history{max-height:180px;overflow:auto;margin-top:9px;padding:0 10px;border-radius:15px;background:#fff}
.tris-focus-calendar-stat-history>.tris-focus-calendar-stats-heading{position:sticky;top:0;padding:8px 0;background:#fff}
.tris-focus-calendar-stat-entry{display:flex;align-items:center;gap:12px;min-height:36px;border-bottom:1px solid #ECEAE7;font-size:12px}
.tris-focus-calendar-stat-entry time{width:72px;flex:none;color:#858585}
.tris-focus-calendar-stat-entry span{color:#2A1F1A}
.tris-focus-sheet{position:fixed;inset:auto 0 0;margin:0 auto;width:100%;max-width:640px;max-height:85dvh;border:0;border-radius:28px 28px 0 0;background:white;color:#222;padding:0;overflow:auto;overscroll-behavior:contain}
.tris-focus-sheet::backdrop{background:#0005}
.tris-focus-sheet-content{padding:20px 20px max(24px,env(safe-area-inset-bottom));display:flex;flex-direction:column;gap:12px}
.tris-focus-sheet-heading{display:flex;align-items:center;justify-content:space-between;gap:12px;font-size:18px}
.tris-focus-sheet-heading button{font-size:26px;color:#777;width:40px;height:40px}
.tris-focus-sheet input,.tris-focus-sheet textarea{width:100%;border:0;border-radius:16px;background:#F5F5F5;padding:12px;font:inherit}


.tris-focus-edit-options{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:6px}
.tris-focus-edit-options button{background:#F0F0F0;border-radius:12px;min-height:44px;border:1px solid transparent}
.tris-focus-edit-options button.choice-planned_work{background:#F0F7F1;color:#417850}
.tris-focus-edit-options button.choice-regular_day_off{background:#FCE8E8;color:#A72B2B}
.tris-focus-edit-options button.choice-approved_absence{background:#FFF2CC;color:#805B00}
.tris-focus-edit-options button.chosen{border-color:transparent;box-shadow:none;font-weight:650;text-decoration:underline;text-underline-offset:4px;text-decoration-thickness:2px}

/* External widget handoff is one Android window animation, not a second panel animation. */
.tris-focus-frame.is-widget-arrival,
.tris-focus-frame.is-widget-arrival * { transition: none !important; animation: none !important; }

/* Expanded planner replaces the global dock with contextual actions. */
.tris-focus-task-action-reveal{position:fixed;z-index:45;left:50%;width:min(100%,768px);pointer-events:none}
:global(.tris-app-shell:has(.tris-focus-panel.is-expanded) .tris-dock){opacity:0;translate:0 calc(100% + var(--tris-dock-bottom,40px));visibility:hidden;pointer-events:none}
.tris-focus-planner-title{font-size:var(--tris-planner-heading-size,19px);font-weight:700;line-height:1.3;padding:8px 0}
.tris-focus-week-timeline{padding-bottom:12px;touch-action:pan-y;overflow:hidden;outline:none}
.tris-focus-shared-date{pointer-events:auto;touch-action:none}
.tris-focus-shared-date button{touch-action:none}
.tris-focus-planner-title{background:none;border:0;text-align:left;touch-action:none}
.tris-focus-scope-hint{font-size:15px;color:#777;margin-left:6px}
.tris-focus-month-reveal{transform-origin:top center;animation:tris-focus-month-reveal 240ms cubic-bezier(.22,.61,.36,1) both}
@keyframes tris-focus-month-reveal{from{opacity:.55;transform:scaleY(.94) translateY(-6px)}to{opacity:1;transform:none}}
@media(prefers-reduced-motion:reduce){.tris-focus-month-reveal{animation:none}}
.tris-focus-week-timeline .tris-focus-week-nav{height:30px;text-transform:capitalize}
.tris-focus-week-timeline .tris-focus-date-grid button{min-height:44px;gap:2px;font-size:16px}
.tris-focus-week-timeline .tris-focus-date-grid small{font-size:10px;font-weight:500;color:#858585}
.tris-focus-week-timeline .tris-focus-date-grid button.selected{background:#edf1f7;border-color:transparent;color:#213259}
.tris-focus-task-action-reveal{bottom:var(--tris-dock-bottom,40px);background:transparent}
.tris-focus-task-action-reveal::before,.tris-focus-task-action-reveal::after{content:none;position:absolute;left:0;right:0;pointer-events:none}
.tris-focus-task-action-reveal::before{height:20px;bottom:100%;background:linear-gradient(to bottom,#ffffff00,#fff)}
.tris-focus-task-action-reveal::after{height:var(--tris-dock-bottom,40px);top:100%;background:#fff}
.tris-focus-task-actions{display:grid;grid-template-columns:1fr auto 1fr;width:100%;gap:8px;padding-inline:12px;touch-action:none}
.tris-focus-task-action-reveal.is-visible .tris-focus-task-actions{pointer-events:auto}
.tris-focus-task-actions,.tris-focus-task-actions .tris-focus-create-task,.tris-focus-task-actions .tris-focus-dock-text{touch-action:none;user-select:none}
.tris-focus-dock-back{display:flex;align-items:center;justify-content:center;gap:6px;touch-action:none}
.tris-focus-dock-back svg{width:18px;height:18px}
.tris-focus-undo{position:fixed;z-index:46;left:50%;bottom:calc(var(--tris-dock-bottom,40px) + var(--tris-nav-height,50px) + 10px);transform:translateX(-50%);display:flex;align-items:center;justify-content:space-between;gap:14px;width:max-content;max-width:calc(100% - 32px);border-radius:16px;background:#222;color:#fff;padding:6px 12px;font-size:13px}
.tris-focus-undo button{border:0;background:transparent;color:inherit;font-weight:600;min-height:44px;padding:0 6px}
.tris-focus-undo button:disabled{opacity:.5}
.tris-focus-task-actions .tris-focus-create-task,.tris-focus-dock-center{grid-column:2;grid-row:1;justify-self:center}
.tris-focus-dock-left{grid-column:1;grid-row:1;justify-self:start}
.tris-focus-dock-right{grid-column:3;grid-row:1;justify-self:end}
.tris-focus-dock-text{height:var(--tris-nav-height,50px);min-width:var(--tris-nav-cell,65px);box-sizing:border-box;padding:0 12px;border:0;border-radius:999px;background:transparent;color:#222;font-family:inherit;font-size:13px;font-weight:600;line-height:1.1;pointer-events:auto;white-space:nowrap;touch-action:manipulation}
.tris-focus-dock-text[aria-pressed="true"]{color:#111;font-weight:650;background:transparent}
.tris-focus-dock-blue{background:radial-gradient(ellipse at 50% -22%,#78b3f5 0%,#b9dcfb 58%,#e6f4ff 100%);color:#183c61}
.tris-focus-task-action-reveal:not(.is-visible) .tris-focus-dock-text{pointer-events:none}
.tris-focus-scroll.has-task-action{--focus-action-reserve:var(--focus-dock-reserve)}
.tris-focus-day-event{border-bottom:1px dashed #DDD}
.tris-focus-event-toggle{width:100%;align-items:center;text-align:left;background:none;border:0;min-height:44px}
.tris-focus-event-title{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:14px}
.tris-focus-event-arrow{width:16px;height:16px;flex:none;color:#888;transition:transform 150ms ease}
.tris-focus-event-arrow.opened{transform:rotate(180deg)}
.tris-focus-event-expanded{display:grid;gap:6px;padding:0 0 12px 35px;overflow-wrap:anywhere}
.tris-focus-event-expanded small{color:#858585;font-size:11px}
.tris-focus-event-expanded a{color:#183c61;font-size:13px;text-decoration:underline}


.tris-focus-date-grid.is-month button.is-today.planned_work{background:#EDF6EF;color:#417850}
.tris-focus-date-grid.is-month button.is-future.regular_day_off,.tris-focus-date-grid.is-month button.is-future.regular_day_off.selected{background:#FFF2F2;color:#A72B2B}
.tris-focus-date-grid.is-month button.request-declined::before{content:'';position:absolute;right:4px;top:4px;width:6px;height:6px;background:#B66A6A;border-radius:50%}
.tris-focus-date-grid.is-month button.is-future.regular_day_off.outside{opacity:.75}
.tris-focus-day-dot{width:12px;height:12px;border-radius:50%;flex:none;background:#E6E8EB}
.tris-focus-day-dot.planned_work{background:#B6D48E}
.tris-focus-day-dot.regular_day_off{background:#EBA9A9}
.tris-focus-day-dot.approved_absence{background:#E9CD76}
.tris-focus-event-toggle .tris-focus-detail-body{text-align:left;overflow:hidden}
.tris-focus-event-toggle .tris-focus-detail-reason.is-truncated{display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.tris-focus-event-toggle .tris-focus-event-title{font-size:19px;font-weight:600;line-height:1.25;letter-spacing:-.02em;white-space:normal;overflow-wrap:anywhere}
.tris-focus-event-toggle .tris-focus-detail-icon{align-self:center;margin-top:0}
.tris-focus-event-toggle{min-height:68px;border-bottom:0}
.tris-focus-detail-event time{flex:none;margin-inline-start:auto;max-width:42%;text-align:right;font-size:14px;font-variant-numeric:tabular-nums;color:#858585;font-weight:400}
.tris-focus-event-expanded:empty{display:none}
.tris-focus-request-history{padding:16px 0}
.tris-focus-request-history h3{font-size:15px;font-weight:650;margin-bottom:4px}
.tris-focus-request-entry{display:grid;gap:6px;padding:12px 0;border-bottom:1px dashed #DDD}
.tris-focus-request-heading{display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:13px}
.tris-focus-request-heading strong{font-weight:600}
.tris-focus-request-heading span,.tris-focus-request-entry small{font-size:12px;color:#777}
.tris-focus-request-heading .request-approved{color:#417850}
.tris-focus-request-heading .request-rejected{color:#A72B2B}
.tris-focus-request-heading .request-pending{color:#94701F}
.tris-focus-request-entry p{font-size:14px;white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.45}
.tris-focus-request-entry .tris-focus-request-comment{color:#777;font-size:13px}

/* One calendar grid: a compact month with day details, or expanded event lanes. */
.tris-calendar-filter-button{margin-left:auto;display:grid;place-items:center;min-width:44px;min-height:44px;background:none;border:0;color:#777;touch-action:manipulation}
.tris-calendar-filter-button svg{width:24px;height:24px}
.tris-calendar-layer-options{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 10px}
.tris-calendar-layer-options button{background:#f4f4f4;border:1px solid transparent;border-radius:20px;padding:8px 12px;font-size:13px;color:#777;touch-action:manipulation}
.tris-calendar-layer-options button[aria-pressed=true]{color:#252525;border-color:#aaa;background:white}
.tris-focus-month-reveal .tris-focus-week{min-height:44px;align-content:start;margin-bottom:5px;transition:min-height 340ms cubic-bezier(.22,.75,.22,1)}
.tris-focus-month-reveal.is-full-month .tris-focus-week{min-height:max(56px,calc((100dvh - var(--focus-date-bottom) - var(--focus-action-reserve) - 154px) / var(--calendar-weeks)))}
.tris-calendar-lane-reveal{display:grid;grid-template-rows:0fr;opacity:0;transition:grid-template-rows 440ms cubic-bezier(.16,.84,.24,1),opacity 300ms ease}
.is-full-month .tris-calendar-lane-reveal{grid-template-rows:1fr;opacity:1}
.tris-calendar-lane-inner{min-height:0;overflow:hidden;display:grid;gap:3px;align-content:start}
.tris-calendar-markers{display:flex;position:absolute;bottom:2px;left:50%;transform:translateX(-50%);align-items:center;gap:3px;height:4px;transition:opacity 180ms ease}
.tris-calendar-markers>span{display:block;width:4px;height:4px;border-radius:50%;background:#687e9a}
.tris-calendar-markers .marker-task{background:#4b88c9}
.tris-calendar-markers .marker-personal{background:#9682b8}
.tris-calendar-markers .marker-attention{background:#c59b4b}
.tris-calendar-markers .marker-risk{background:#b95757}
.tris-calendar-markers .marker-work{background:#777}
.is-full-month .tris-calendar-markers{opacity:0}
.tris-focus-month-reveal .tris-focus-date-grid.is-month button.selected::after{bottom:8px}
.tris-calendar-expand-handle{display:grid;place-items:center;width:100%;height:28px;touch-action:none;user-select:none;background:none;border:0;cursor:ns-resize}
.tris-calendar-expand-handle>span{width:34px;height:4px;border-radius:4px;background:#d2d2d2}
.tris-focus-calendar-stats>summary{cursor:pointer;font-size:14px;color:#666;touch-action:manipulation}
.tris-focus-calendar-stats[open]>summary{margin-bottom:10px}
@media(prefers-reduced-motion:reduce){.tris-focus-month-reveal .tris-focus-week,.tris-calendar-lane-reveal,.tris-calendar-markers{transition:none}}

/* A single grid stays mounted from hidden -> selected week -> month.
   Fractional grid rows follow the finger, and settle with the same easing. */
.tris-calendar-morph{padding:0}
.tris-calendar-morph .tris-focus-week:not(.is-week-strip):not(.is-selected-week){padding-inline:var(--focus-gutter)}
.tris-calendar-morph .tris-calendar-tools{padding-inline:var(--focus-gutter)}
.tris-calendar-morph .tris-calendar-field,.tris-calendar-morph .tris-focus-calendar-field,.tris-calendar-morph .tris-focus-calendar-stats{margin-inline:var(--focus-gutter)}
.tris-calendar-morph .tris-calendar-layer-options{padding-inline:var(--focus-gutter)}
.tris-timeline-reveal,.tris-calendar-day-reveal{display:grid;grid-template-rows:0fr;transition:grid-template-rows 440ms cubic-bezier(.16,.84,.24,1),opacity 300ms cubic-bezier(.2,.8,.2,1)}
.tris-timeline-inner{min-height:0;overflow:hidden}
.tris-calendar-day-reveal{grid-template-rows:1fr}
.tris-calendar-day-reveal>.tris-timeline-inner{overflow:clip}
.tris-calendar-morph .tris-focus-week{align-content:start;margin-bottom:5px;min-height:calc(46px + var(--full-progress,0) * (max(56px,calc((100dvh - var(--focus-calendar-top) - var(--focus-action-reserve) - 114px) / var(--calendar-weeks))) - 46px));transition:min-height 440ms cubic-bezier(.16,.84,.24,1)}
.tris-calendar-morph .tris-focus-date-grid.is-month button.selected::after{bottom:8px}
.tris-calendar-morph .tris-calendar-markers{opacity:calc(1 - var(--full-progress,0))}
.tris-calendar-tools{display:grid;grid-template-columns:44px 1fr 44px;align-items:center}
.tris-calendar-tools .tris-calendar-expand-handle{grid-column:2;min-height:44px}
.tris-calendar-tools .tris-calendar-filter-button{grid-column:3}
.tris-calendar-morph .tris-calendar-layer-options{margin:0 0 12px}
.tris-team-load{display:block;position:absolute;left:5px;right:5px;top:3px;height:2px;border-radius:4px;background:#a0a0a0}
.tris-team-load.team-good{background:#5b9b70}
.tris-team-load.team-warning{background:#d2a74e}
.tris-team-load.team-critical{background:#c96c65}
.is-timeline-moving .tris-timeline-reveal,.is-timeline-moving .tris-focus-week,.is-timeline-moving .tris-calendar-lane-reveal,.is-timeline-moving .tris-calendar-markers,.tris-calendar-day-reveal.is-timeline-moving{transition:none!important}
@media(prefers-reduced-motion:reduce){.tris-timeline-reveal,.tris-calendar-day-reveal,.tris-calendar-morph .tris-focus-week{transition:none}}

/* Week navigation is intentionally just typography. The rail itself is
   viewport-wide; each of its three pages owns the usual content gutter. */
.tris-calendar-morph .tris-focus-week.is-selected-week:not(.is-week-strip){min-height:max(calc(60px - 14px * var(--week-to-month,1)),calc(46px + var(--full-progress,0) * (max(56px,calc((100dvh - var(--focus-calendar-top) - var(--focus-action-reserve) - 114px) / var(--calendar-weeks))) - 46px)))}
.tris-calendar-morph .tris-focus-week.is-selected-week{position:relative;padding-inline:0}
.tris-calendar-morph .tris-focus-week.is-week-strip{padding-inline:0;min-height:60px;margin-bottom:5px}
.tris-focus-week.is-selected-week .tris-calendar-lane-reveal{padding-inline:var(--focus-gutter)}
.tris-week-viewport{position:relative;width:100%;overflow:hidden;touch-action:pan-y;z-index:1;pointer-events:none}
.tris-week-viewport.is-week-interactive{pointer-events:auto}
.tris-week-rail{display:flex;width:100%;will-change:transform;transition-property:none}
.tris-week-rail.is-settling{transition-property:transform;transition-timing-function:cubic-bezier(.16,.84,.24,1)}
.tris-week-page{box-sizing:border-box;flex:0 0 100%;min-width:0;display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:4px;padding-inline:var(--focus-gutter)}
.tris-week-day{display:flex;flex-direction:column;justify-content:center;align-items:center;gap:3px;min-width:0;min-height:58px;padding:4px 0;border:1px solid transparent;border-radius:14px;background:transparent;color:#777;font:inherit;touch-action:pan-y;user-select:none;transition:background-color 220ms ease,color 180ms ease}
.tris-week-day-number{font-size:20px;line-height:1.15;font-weight:600;letter-spacing:-.03em;font-variant-numeric:tabular-nums}
.tris-week-day.is-today:not(.is-selected) .tris-week-day-number{color:#317ab4}
.tris-week-day.is-selected{background:#e5f1fc;color:#2468a1}
.tris-week-day:focus-visible{outline:2px solid #6d849e;outline-offset:-2px}
.tris-calendar-morph.is-week-strip-mode .tris-focus-month-content{animation:none}
.tris-focus-task-mark{flex-shrink:0;align-self:center;padding:0}
@media(prefers-reduced-motion:reduce){.tris-week-rail.is-settling,.tris-week-day{transition:none}}

/* Keep the same date typography and quiet selected-day pill at month scale.
   Work status colors and the separate team load bar remain independent. */
.tris-calendar-morph .tris-focus-date-grid.is-month button{min-height:46px;height:46px;border-radius:13px;font-size:19px;font-weight:550;line-height:1.15;letter-spacing:-.025em;font-variant-numeric:tabular-nums;transition:background-color 220ms ease,color 180ms ease,box-shadow 180ms ease,opacity 180ms ease}
.tris-calendar-morph .tris-focus-date-grid.is-month button.selected{background:#edf1f7;color:#213259;font-weight:650;border-color:transparent;box-shadow:none}
.tris-calendar-morph .tris-focus-date-grid.is-month button.selected.planned_work:not(.not-completed){background:#e3f0e5;color:#417850;box-shadow:inset 0 0 0 1px #91b5a0}
.tris-calendar-morph .tris-focus-date-grid.is-month button.selected.regular_day_off{background:#fce8e8;color:#a72b2b;box-shadow:inset 0 0 0 1px #dca3a3}
.tris-calendar-morph .tris-focus-date-grid.is-month button.selected.is-future.regular_day_off{background:#fff2f2}
.tris-calendar-morph .tris-focus-date-grid.is-month button.selected.approved_absence{background:#fff2cc;color:#805b00;box-shadow:inset 0 0 0 1px #e7cd84}
.tris-calendar-morph .tris-focus-date-grid.is-month button.selected::after{display:none}
.tris-calendar-morph .tris-focus-date-grid.is-month button.is-today:not(.selected)>span:first-child{color:#c4544b;font-weight:650}
.tris-calendar-morph .tris-calendar-markers{bottom:4px}
.tris-calendar-morph .tris-focus-date-grid.is-month button.request-declined::before{top:auto;bottom:5px;right:5px;width:4px;height:4px}
.tris-calendar-morph .tris-focus-bar{height:22px;line-height:22px;border-radius:6px;font-size:11px}
.tris-calendar-tools{display:flex;justify-content:center}
.tris-calendar-tools .tris-calendar-expand-handle{min-height:36px}
.tris-calendar-person-context{display:flex;align-items:center;justify-content:center;gap:6px;width:100%;min-height:44px;background:transparent;border:0;color:#666;font:inherit;font-size:14px}
.tris-calendar-person-context svg{width:16px;height:16px}
.tris-focus-task-actions .tris-focus-dock-icon{display:grid;place-items:center;box-sizing:border-box;width:var(--tris-nav-height,50px);height:var(--tris-nav-height,50px);min-width:44px;min-height:44px;padding:0;border:0;border-radius:50%;background:#f3f4f6;color:#41464c;touch-action:none;user-select:none;pointer-events:auto;transition:background-color 180ms ease,transform 200ms ease}
.tris-focus-task-actions .tris-focus-dock-icon:active{transform:scale(.94);background:#e9ecf0}
.tris-focus-task-actions .tris-focus-dock-icon svg{width:22px;height:22px}
.tris-focus-task-actions .tris-focus-dock-icon:focus-visible{outline:2px solid #6d849e;outline-offset:2px}
.tris-focus-task-action-reveal:not(.is-visible) .tris-focus-dock-icon{pointer-events:none}
.tris-calendar-person-row svg,.tris-calendar-person-list button svg{width:20px;height:20px;flex:none}
.tris-calendar-sheet-done{min-height:44px;padding:0 6px;border:0;background:transparent;color:#317ab4;font-size:15px;font-weight:600;touch-action:manipulation}
.tris-calendar-sheet-layers{display:flex;flex-wrap:wrap;gap:6px;padding:4px 0 12px}
.tris-calendar-filter-chip{display:inline-flex;align-items:center;justify-content:center;min-height:40px;padding:0 14px;border:0;border-radius:999px;background:#F2F2F2;color:#555;font:inherit;font-size:14px;font-weight:500;line-height:1.2;touch-action:manipulation;transition:background-color 180ms ease,color 180ms ease}
.tris-calendar-filter-chip[aria-pressed=true]{background:#2A1F1A;color:#fff}
.tris-calendar-filter-chip:focus-visible,.tris-calendar-sheet-done:focus-visible{outline:2px solid #317ab4;outline-offset:2px}
.tris-calendar-stats-details{padding:0 0 6px;border-top:1px solid #ededed}
.tris-calendar-stats-details summary{display:flex;align-items:center;justify-content:space-between;gap:8px;list-style:none;padding:12px 0;color:#747b85;font-size:14px;cursor:pointer}
.tris-calendar-stats-details summary::-webkit-details-marker{display:none}
.tris-calendar-stats-details summary svg{width:18px;height:18px;transition:transform 200ms ease}
.tris-calendar-stats-details[open] summary svg{transform:rotate(180deg)}
.tris-calendar-stats-details .tris-focus-calendar-stats-period{background:#f3f4f6;width:max-content;max-width:100%;margin-bottom:6px}
.tris-calendar-stat-line{display:flex;align-items:center;justify-content:space-between;gap:8px;width:100%;min-height:40px;padding:8px 0;background:none;border:0;color:#666;text-align:left;font-size:14px}
.tris-calendar-stat-line strong{font-size:18px;font-weight:650;color:#24272b;font-variant-numeric:tabular-nums}
.tris-calendar-stat-line[aria-expanded=true]{color:#315b9a}
.tris-calendar-stat-records{padding:0 0 6px 10px}
.tris-calendar-person-picker{border-bottom:1px solid #ededed;margin-bottom:12px;padding-bottom:4px}
.tris-calendar-person-row{display:flex;align-items:center;justify-content:space-between;width:100%;min-height:48px;padding:8px 0;gap:10px;border:0;background:none;color:#222;text-align:left;font:inherit;font-size:16px}
.tris-calendar-person-row>span{display:grid;gap:3px}
.tris-calendar-person-row small{font-size:12px;color:#777}
.tris-calendar-person-list{display:grid;gap:4px}
.tris-calendar-person-list input{min-height:44px;width:100%;box-sizing:border-box;border:0;border-radius:12px;padding:0 12px;background:#f3f4f6;font:inherit;font-size:16px}
.tris-calendar-person-list button{display:flex;align-items:center;justify-content:space-between;gap:8px;min-height:44px;text-align:left;border:0;border-bottom:1px solid #ededed;background:none;color:#222;font:inherit;font-size:15px}
.tris-calendar-person-list button[aria-pressed=true]{color:#315b9a}
.tris-calendar-profile-link{display:block;padding:12px 0;color:#315b9a;font-size:14px;text-decoration:none}
@media(prefers-reduced-motion:reduce){.tris-calendar-morph .tris-focus-date-grid.is-month button,.tris-focus-task-actions .tris-focus-dock-icon,.tris-calendar-filter-chip,.tris-calendar-stats-details summary svg{transition:none}}
/* Compact navigation replaces, rather than duplicates, the large date.
   The same selected week and its weekday rail stay mounted through both scales. */
.tris-focus-shared-date{opacity:var(--focus-large-date-opacity,1);transform:translateY(calc(-10px * var(--focus-calendar-progress,0)));transition:opacity 300ms ease,transform 440ms cubic-bezier(.16,.84,.24,1),visibility 0s}
.tris-focus-shared-date.is-compact-hidden{visibility:hidden;pointer-events:none;transition:opacity 300ms ease,transform 440ms cubic-bezier(.16,.84,.24,1),visibility 0s 440ms}
.tris-focus-shared-date.is-compact-hidden button{pointer-events:none}
.tris-focus-compact-header{display:grid;grid-template-rows:0fr;min-width:0;width:100%;transition:grid-template-rows 440ms cubic-bezier(.16,.84,.24,1),opacity 260ms ease}
.tris-focus-compact-header-inner{min-height:0;overflow:hidden}
.tris-focus-compact-month{display:flex;align-items:center;gap:7px;min-height:40px;padding:0;border:0;background:transparent;color:#2A1F1A;font:inherit;font-size:26px;font-weight:650;letter-spacing:-.025em;text-transform:capitalize;touch-action:none}
.tris-focus-compact-year{color:#898989;font-weight:500;font-variant-numeric:tabular-nums}
.tris-focus-compact-month svg{width:17px;height:17px;color:#858585;transition:transform 240ms ease}
.tris-focus-compact-month svg.is-open{transform:rotate(180deg)}
.tris-focus-compact-month:focus-visible{outline:2px solid #317ab4;outline-offset:3px;border-radius:4px}
.tris-focus-frame.is-focus-timeline-dragging .tris-focus-panel-header,.tris-focus-frame.is-focus-timeline-dragging .tris-focus-shared-date,.tris-focus-frame.is-focus-timeline-dragging .tris-focus-compact-header{transition:none}
.tris-focus-month-content{position:relative}
.tris-focus-month-content.is-adjacent-month{position:absolute}
.tris-calendar-weekday-page{box-sizing:border-box;width:100%;display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:4px;padding-inline:var(--focus-gutter);align-items:center;height:22px;color:#8b8b8b;font-size:10px;font-weight:500;line-height:1.2;text-transform:uppercase;letter-spacing:.025em;text-align:center}
.tris-week-day-label{position:absolute;top:36px;font-size:10px;line-height:12px;font-weight:500;text-transform:uppercase;letter-spacing:.025em;color:#8b8b8b;opacity:var(--week-label-opacity,0);transition:opacity 220ms ease;pointer-events:none}
.tris-week-day.is-selected .tris-week-day-label{color:#2468a1}
.tris-calendar-morph .tris-week-page button.tris-week-day{position:relative;min-height:calc(58px - 12px * var(--week-to-month,0));height:calc(58px - 12px * var(--week-to-month,0));padding:calc(8px + 4px * var(--week-to-month,0)) 0 0;justify-content:flex-start;transition:height 440ms cubic-bezier(.16,.84,.24,1),padding 440ms cubic-bezier(.16,.84,.24,1),background-color 220ms ease,color 180ms ease}
.tris-calendar-morph .tris-week-day-number{font-size:calc(20px - var(--week-to-month,0) * 1px);line-height:1.15;transition:font-size 440ms cubic-bezier(.16,.84,.24,1)}
.is-timeline-moving .tris-week-day-label,.is-timeline-moving .tris-week-page button.tris-week-day,.is-timeline-moving .tris-week-day-number{transition:none!important}
@media(prefers-reduced-motion:reduce){.tris-focus-shared-date,.tris-focus-shared-date.is-compact-hidden,.tris-focus-compact-header,.tris-week-day-label,.tris-calendar-morph .tris-week-page button.tris-week-day,.tris-calendar-morph .tris-week-day-number{transition:none}}
.is-timeline-moving .tris-calendar-weekday-viewport,.is-timeline-moving .tris-calendar-weekday-rail.is-settling{transition:none!important}
/* Compact preview extends to the screen edge. The shell's existing fade
   and floating navigation sit above it; do not mask rows at the dock. */
.tris-focus-scroll.is-compact-list{
    -webkit-mask-image:none;
    mask-image:none;
}
.tris-focus-task-copy{padding:10px 0;gap:0}
.tris-focus-task-copy .tris-focus-task-title{font-size:18px;font-weight:550;line-height:1.3;letter-spacing:-.02em}
.tris-focus-task{gap:12px;min-height:64px;border-bottom-color:#ededed}
.tris-focus-task-copy,.tris-focus-panel:not(.is-expanded) .tris-focus-task-copy{min-height:64px}
.tris-focus-panel:not(.is-expanded) .tris-focus-task{min-height:64px}
.tris-focus-panel:not(.is-expanded) .tris-focus-task-copy .tris-focus-task-title{display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;overflow:hidden}
.tris-focus-frame.is-focus-timeline-dragging .tris-focus-scroll{overflow-anchor:none}
/* One semantic day heading, with exact date at the trailing edge.
   Its width adapts to the longest Russian weekday on smaller phones. */
.tris-focus-date-group{min-height:58px;flex:1;min-width:0}
.tris-focus-date-button{font-size:clamp(22px,7.6vw,38px);font-weight:700;line-height:1.16;letter-spacing:-.045em;text-transform:capitalize;text-align:left;max-width:100%}
.tris-focus-date-button .tris-focus-weekday-motion{white-space:nowrap}
.tris-focus-month-meta{flex:none;margin-inline-start:auto;max-width:43%;font-size:clamp(14px,4.5vw,19px);line-height:1.2;text-transform:none}
.tris-focus-month-name{text-transform:none;white-space:nowrap}
.tris-focus-header-year{font-size:13px;color:#858585}
/* Only personal/ritual items get category accents. Ordinary active icons are
   blue; overdue and completed always override category colors. Times stay neutral. */
.tris-focus-task:not(.done):not(.overdue)[data-task-tone="amber"] .tris-focus-task-mark{--task-icon-ink:#A67A4F;--task-icon-tint:#EAD6BF}
.tris-focus-task:not(.done):not(.overdue)[data-task-tone="violet"] .tris-focus-task-mark{--task-icon-ink:#7460AD;--task-icon-tint:#E4DAF5}
.tris-focus-task:not(.done):not(.overdue)[data-task-tone] .tris-focus-task-mark{color:var(--task-icon-ink)}
.tris-focus-task:not(.done):not(.overdue)[data-task-tone] .tris-focus-task-mark :deep([fill="#B5B5B5"]){fill:var(--task-icon-tint)}
.tris-focus-task:not(.done):not(.overdue)[data-task-tone] .tris-focus-task-mark :deep([fill="#222"]){fill:var(--task-icon-ink)}
.tris-focus-task:not(.done):not(.overdue)[data-task-tone] .tris-focus-task-mark :deep([stroke="#222"]){stroke:var(--task-icon-ink)}
.tris-focus-detail-icon[data-event-icon]{--event-ink:#858585}
.tris-focus-detail-icon[data-event-icon="birthday"]{--event-ink:#D36880}
.tris-focus-detail-icon[data-event-icon="holiday"]{--event-ink:#C58D31}
.tris-focus-detail-icon[data-event-icon="anniversary"]{--event-ink:#7460AD}
@media(max-width:350px){.tris-focus-date-button{font-size:clamp(20px,7vw,25px)}.tris-focus-month-meta{font-size:14px}}
/* Shared rhythm for tasks and calendar events. */
.tris-focus-task,.tris-focus-event-toggle{gap:10px;min-height:58px}
.tris-focus-task,.tris-focus-day-event{border-bottom:1px dotted #dedede}
.tris-focus-task-copy,.tris-focus-panel:not(.is-expanded) .tris-focus-task-copy{min-height:58px;padding:8px 0}
.tris-focus-panel:not(.is-expanded) .tris-focus-task{min-height:58px}
.tris-focus-task-copy .tris-focus-task-title,.tris-focus-event-toggle .tris-focus-event-title{font-size:17px;font-weight:600;line-height:1.3;letter-spacing:-.025em}
.tris-focus-task-mark .tris-focus-shared-icon,.tris-focus-detail-icon{width:20px;height:20px}
.tris-focus-task-mark{flex-basis:24px;width:24px}
.tris-focus-detail-icon{flex-basis:24px;display:grid;place-items:center}
.tris-focus-task time,.tris-focus-detail-event time{color:#858585;font-size:13px;font-weight:400;text-align:right}
/* Keep the selected day header stationary at every timeline depth. */
.tris-focus-shared-date{opacity:1;transform:none;visibility:visible}
.tris-focus-month-name{display:flex;flex-direction:column;align-items:flex-end;text-align:right}
.tris-focus-month-name span:first-child{color:#555;font-size:19px;font-weight:600}
.tris-focus-month-name span:last-child{color:#858585;font-size:16px}
.tris-focus-compact-header{display:none}
.tris-focus-panel-header{padding-top:calc(18px + (var(--focus-date-bottom) - 18px) * var(--focus-open-progress))}
.tris-focus-scroll.is-task-list,.tris-focus-scroll.is-compact-list{-webkit-mask-image:none;mask-image:none}
.tris-focus-task-action-reveal,.tris-focus-task-actions{background:transparent}
.tris-focus-task-action-reveal::before,.tris-focus-task-action-reveal::after{display:none}
.tris-focus-date-number{font-variant-numeric:lining-nums tabular-nums;line-height:1}
.tris-focus-date-button{font-size:clamp(48px,16vw,72px);line-height:1}
.tris-focus-date-group{min-height:72px}
.tris-focus-month-name span{text-transform:capitalize}
/* Calendar context belongs to the planner header, not a separate page. */
.tris-focus-panel-header{flex-direction:column;align-items:stretch}
.tris-calendar-context-reveal{width:100%;min-width:0}
.tris-calendar-context-switch{display:grid;grid-template-columns:1fr 1fr;gap:3px;padding:3px;margin:6px 0 9px;border-radius:13px;background:#f0f1f3;touch-action:manipulation}
.tris-calendar-context-switch button{min-height:37px;border:0;border-radius:10px;background:transparent;color:#777;font:inherit;font-size:13px;font-weight:550;touch-action:manipulation}
.tris-calendar-context-switch button[aria-pressed=true]{background:white;color:#23272c;box-shadow:0 1px 4px #0000000b}
.tris-calendar-context-switch button:focus-visible{outline:2px solid #317ab4;outline-offset:1px}
/* The day heading gives its space to the same calendar rail. Keep the
   main screen untouched; frost remains independent from date typography. */
.tris-focus-shared-date.is-planner-header>.tris-focus-date-group,
.tris-focus-shared-date.is-planner-header>.tris-focus-month-meta{
    opacity:var(--focus-large-date-opacity,1);
    transform:scale(calc(1 - .18 * var(--focus-calendar-progress,0)));
    transition:opacity 220ms ease,transform var(--focus-motion);
}
.tris-focus-shared-date.is-planner-header>.tris-focus-date-group{transform-origin:left center}
.tris-focus-shared-date.is-planner-header>.tris-focus-month-meta{transform-origin:right center}
.tris-focus-shared-date.is-planner-header.is-compact-hidden{visibility:visible;pointer-events:none}
.tris-focus-shared-date.is-planner-header.is-compact-hidden::before{pointer-events:none}
.tris-focus-shared-date.is-planner-header .tris-focus-month-name span{font-size:clamp(14px,4.5vw,19px);font-weight:550}
.tris-focus-frame.is-focus-timeline-dragging .tris-focus-shared-date.is-planner-header>*{transition:none}
.tris-focus-frame.is-focus-timeline-dragging .tris-focus-panel-header{transition:none}
.tris-focus-panel.is-expanded .tris-focus-panel-header{
    padding-top:calc(var(--focus-date-bottom) - (var(--focus-date-bottom) - var(--focus-date-top)) * var(--focus-calendar-progress,0));
}
.tris-focus-panel .tris-focus-compact-header{display:grid}
.tris-focus-task-action-reveal{
    box-sizing:border-box;touch-action:none;user-select:none;
    bottom:max(0px,calc(var(--tris-dock-bottom,40px) - 12px));
    padding:12px 0;
}
.tris-focus-task-action-reveal.is-visible{pointer-events:auto}
/* Keep the actual button positions: the extra transparent space is hit area. */
.tris-focus-task-action-reveal .tris-focus-task-actions{box-sizing:border-box;min-height:var(--tris-nav-height,50px)}
@media(prefers-reduced-motion:reduce){
    .tris-focus-shared-date.is-planner-header>*{transition:none}
}
</style>
