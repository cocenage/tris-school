<script setup>
import { computed, onMounted, onBeforeUnmount, ref } from 'vue';

const props = defineProps({ endpoint: { type: String, required: true }, focusMode: Boolean, avatar: String, iconTemplates: {type:Object, default:()=>({})} });
const snapshot = ref(null);
const phase = ref('loading');
const changed = ref(new Set());
const clock = ref(new Date());
let timer, controller;
let disposed = false;
let refreshPending = false;
const panel = ref(null);
const frame = ref(null);
const expanded = ref(false);
const dragTop = ref(null);
const tab = ref('tasks');
const pendingTask = ref(null);
const taskError = ref('');
const avatarFailed = ref(false);
let gesture = null, skipClickUntil = 0;
const expandedTop = 'min(42%, max(64px, calc(env(safe-area-inset-top, 0px) + 24px)))';
const panelTop = computed(() => dragTop.value !== null ? dragTop.value+'px' : expanded.value ? expandedTop : '42%');
function topLimit() {
    if (!frame.value) return 64;
    const safe = parseFloat(getComputedStyle(frame.value).getPropertyValue('--focus-safe-top')) || 0;
    return Math.min(frame.value.clientHeight*.42, Math.max(64, safe+24));
}
const tasks = computed(() => snapshot.value?.focus?.tasks ?? []);
const calendar = computed(() => snapshot.value?.focus?.calendar ?? null);
const monthTitle = computed(() => new Intl.DateTimeFormat('ru-RU', {month:'long',year:'numeric',timeZone:timezone}).format(date.value));
const calendarCells = computed(() => {
    if (!calendar.value?.length) return [];
    const first = new Date(calendar.value[0].date + 'T12:00:00Z');
    return Array((first.getUTCDay()+6)%7).fill(null).concat(calendar.value);
});
const stateLabels = {
    planned_work:'Рабочий день', regular_day_off:'Выходной', approved_absence:'Согласованное отсутствие',
    no_work:'Работа не назначена', unknown_schedule:'График неизвестен', not_employed:'До начала работы',
};
function go(event, url) {
    if (!url || !props.focusMode || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || !window.Livewire?.navigate) return;
    event.preventDefault();
    window.Livewire.navigate(url);
}
function beginDrag(event) {
    if (!event.isPrimary || event.button !== 0 || !frame.value || !panel.value) return;
    skipClickUntil = 0;
    gesture = {id:event.pointerId, y:event.clientY, x:event.clientX, top:panel.value.getBoundingClientRect().top-frame.value.getBoundingClientRect().top, moved:false};
}
function moveDrag(event) {
    if (!gesture || gesture.id !== event.pointerId) return;
    const dy = event.clientY-gesture.y;
    if (!gesture.moved && (Math.abs(dy)<8 || Math.abs(dy)<Math.abs(event.clientX-gesture.x))) return;
    if (!gesture.moved) {
        gesture.moved=true;
        event.currentTarget.setPointerCapture(event.pointerId);
    }
    dragTop.value = Math.max(topLimit(), Math.min(frame.value.clientHeight*.42,gesture.top+dy));
}
function finishDrag(event, cancelled=false) {
    if (!gesture || gesture.id !== event.pointerId) return;
    if (gesture.moved) {
        skipClickUntil = performance.now()+350;
        if (!cancelled) {
            const dy = event.clientY-gesture.y;
            expanded.value = Math.abs(dy)>24 ? dy<0 : dragTop.value<(topLimit()+frame.value.clientHeight*.42)/2;
        }
    }
    dragTop.value=null;
    gesture=null;
}
function chooseTab(value) {
    if (performance.now()<skipClickUntil) return;
    tab.value=value;
}
function togglePanel() {
    if (performance.now()<skipClickUntil) return;
    expanded.value=!expanded.value;
}
async function mark(task) {
    if (pendingTask.value!==null || phase.value!=='ready' || !task.editable) return;
    pendingTask.value=task.id;
    taskError.value='';
    try {
        const url = destination({action:{type:'navigate',url:task.completion_url}});
        if (!url) throw new Error('Invalid task URL');
        const token = document.querySelector('meta[name="csrf-token"]')?.content;
        if (!token) throw new Error('Missing CSRF token');
        const response=await fetch(url,{method:'POST',credentials:'same-origin',redirect:'error',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':token},body:JSON.stringify({done:!task.done})});
        if (!response.ok) throw new Error('Not saved');
        if (disposed) return;
        // Update only from an authoritative fresh snapshot.
        if (controller) {
            refreshPending=true;
            // Keep the current request from overwriting the saved mark with
            // an older snapshot; the finally handler starts a fresh GET.
            controller.abort();
        } else await refresh();
    } catch {
        if (!disposed) taskError.value='Не удалось сохранить отметку. Попробуй ещё раз.';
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
        phase.value = 'offline';
        return;
    }
    const request = new AbortController();
    controller = request;
    const timeout = setTimeout(() => request.abort(), 10000);
    try {
        const response = await fetch(props.endpoint, {
            headers: { Accept: 'application/json' }, credentials: 'same-origin',
            cache: 'no-store', signal: request.signal, redirect: 'error',
        });
        if (disposed) return;
        if (response.status === 401 || response.status === 403) {
            snapshot.value = null;
            changed.value = new Set();
            phase.value = 'unavailable';
            return;
        }
        if (!response.ok) throw new Error('Pulse unavailable');
        const next = await response.json();
        if (disposed) return;
        if (next.schema_version !== 1 || !Array.isArray(next.segments) ||
            !next.segments.every(s => typeof s.id === 'string' && typeof s.text === 'string')) {
            throw new Error('Invalid Pulse snapshot');
        }
        const previous = snapshot.value;
        if (!previous || previous.version !== next.version) {
            const old = new Map(previous?.segments.map(s => [s.id, JSON.stringify(s)]) ?? []);
            changed.value = new Set(previous ? next.segments.filter(s => old.get(s.id) !== JSON.stringify(s)).map(s => s.id) : []);
        }
        snapshot.value = next;
        phase.value = 'ready';
        const remaining = Date.parse(next.valid_until) - Date.now();
        schedule(Number.isFinite(remaining) ? Math.max(1000, Math.min(30000, remaining)) : 30000);
    } catch {
        if (disposed) return;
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
        clearTimeout(timer);
        return;
    }
    refresh();
}
function onOffline() {
    clearTimeout(timer);
    phase.value = 'offline';
}
onMounted(() => {
    refresh();
    document.addEventListener('visibilitychange', onVisibility);
    window.addEventListener('online', refresh);
    window.addEventListener('offline', onOffline);
    window.addEventListener('pageshow', refresh);
});
onBeforeUnmount(() => {
    disposed = true;
    clearTimeout(timer);
    controller?.abort();
    document.removeEventListener('visibilitychange', onVisibility);
    window.removeEventListener('online', refresh);
    window.removeEventListener('offline', onOffline);
    window.removeEventListener('pageshow', refresh);
});

const icons = {
    task: 'M9 12.75 11.25 15 15 9.75M9 3.75h6A2.25 2.25 0 0 1 17.25 6v.75H19.5v14.5h-15V6.75h2.25V6A2.25 2.25 0 0 1 9 3.75Z',
    calendar: 'M6 3v4m12-4v4M3.75 9h16.5M5.25 5.25h13.5A1.5 1.5 0 0 1 20.25 6.75v12A1.5 1.5 0 0 1 18.75 20.25H5.25a1.5 1.5 0 0 1-1.5-1.5v-12a1.5 1.5 0 0 1 1.5-1.5Z',
    request: 'M8 3.75h6.75l5 5V20.25H4.25V3.75H8m6.75 0v5h5M8 12h8m-8 4h6',
    control: 'M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z',
};
</script>

<template>
    <div ref="frame" :class="{ 'tris-focus-frame': focusMode }">
    <section class="tris-pulse" :class="{ 'tris-pulse-mobile': focusMode }" :style="focusMode ? {bottom: 'calc(100% - '+panelTop+')'} : undefined" aria-label="Пульс">
        <div class="tris-pulse-date">
            <div class="tris-pulse-day">
                <span>{{ day }}</span>
                <span class="tris-pulse-mascot-slot" aria-hidden="true"></span>
            </div>
            <div class="tris-pulse-date-meta">
                <span>{{ weekday }}</span>
                <span>{{ month }}</span>
            </div>
        </div>
        <div v-if="snapshot" class="tris-pulse-copy" aria-live="polite" aria-atomic="true">
            <component
                v-for="segment in snapshot.segments"
                :key="segment.id + ':' + JSON.stringify(segment)"
                :is="phase === 'ready' && destination(segment) ? 'a' : 'span'"
                :href="phase === 'ready' ? destination(segment) : undefined"
                @click="phase === 'ready' && go($event, destination(segment))"
                :class="{ 'tris-pulse-accent': segment.accent, 'tris-pulse-changed': changed.has(segment.id) }"
            ><img v-if="focusMode && segment.id === 'name' && avatar && !avatarFailed" :src="avatar" alt="" class="tris-pulse-avatar" @error="avatarFailed=true"><span v-if="focusMode && segment.accent && iconTemplates[segment.icon]" class="tris-pulse-icon tris-focus-shared-icon" aria-hidden="true" v-html="iconTemplates[segment.icon]"></span><svg v-else-if="segment.accent && icons[segment.icon]" class="tris-pulse-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="icons[segment.icon]" /></svg>{{ segment.text }}</component>
        </div>
        <div v-else-if="phase === 'loading'" class="tris-pulse-skeleton" role="status" aria-label="Загрузка Пульса">
            <span></span><span></span><span></span>
        </div>
        <div v-else class="tris-pulse-copy" role="status">
            {{ phase === 'offline' ? 'Нет подключения к интернету.' : 'Пульс пока недоступен.' }}
        </div>
        <div v-if="phase === 'error' || phase === 'offline'" class="tris-pulse-status">
            <span v-if="snapshot">{{ phase === 'offline' ? 'Нет сети · последние данные' : 'Не удалось обновить · последние данные' }}</span>
            <button v-if="phase === 'error'" type="button" @click="refresh">Повторить</button>
        </div>
    </section>
    <section v-if="focusMode" ref="panel" class="tris-focus-panel" :class="{'is-dragging':dragTop!==null}" :style="{top: panelTop}" aria-label="Рабочая панель">
        <div class="tris-focus-panel-header" @pointerdown="beginDrag" @pointermove="moveDrag" @pointerup="finishDrag($event)" @pointercancel="finishDrag($event,true)" @lostpointercapture="finishDrag($event,true)">
            <button class="tris-focus-handle" type="button" :aria-expanded="expanded" :aria-label="expanded?'Опустить панель':'Поднять панель'" @click="togglePanel"><span></span><svg v-if="expanded" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m6 9 6 6 6-6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
            <div class="tris-focus-tabs" role="group" aria-label="Рабочая панель">
                <button type="button" :class="{active:tab==='tasks'}" :aria-pressed="tab==='tasks'" @click="chooseTab('tasks')">Задачи</button>
                <button type="button" :class="{active:tab==='calendar'}" :aria-pressed="tab==='calendar'" @click="chooseTab('calendar')">Календарь</button>
            </div>
        </div>
        <div class="tris-focus-panel-content">
            <template v-if="tab==='tasks'">
                <p v-if="taskError" class="tris-focus-empty" role="alert">{{ taskError }}</p>
                <p v-if="!snapshot?.focus" class="tris-focus-empty">{{ phase==='loading'?'Загрузка задач…':'Задачи недоступны' }}</p>
                <p v-else-if="!tasks.length" class="tris-focus-empty">На сегодня нет задач.</p>
                <div v-for="task in tasks" :key="task.id" class="tris-focus-task" :class="{done:task.done,overdue:task.overdue}">
                    <button class="tris-focus-task-mark" type="button" :disabled="pendingTask!==null || phase!=='ready' || !task.editable" :aria-pressed="task.done" :aria-label="(task.done?'Снять отметку: ':'Отметить выполненной: ')+task.title" @click="mark(task)">
                        <span class="tris-focus-shared-icon" aria-hidden="true" v-html="iconTemplates[task.done?'control':'request']"></span>
                    </button>
                    <a class="tris-focus-task-title" :href="task.url" @click="go($event,task.url)">{{ task.title }}</a>
                    <time v-if="task.time">{{ task.time }}</time>
                </div>
            </template>
            <template v-else>
                <p v-if="calendar===null" class="tris-focus-empty">{{ phase==='loading'?'Загрузка календаря…':'Личный календарь недоступен' }}</p>
                <template v-else>
                    <div class="tris-focus-month">{{ monthTitle }}</div>
                    <div class="tris-focus-calendar">
                        <span v-for="label in ['Пн','Вт','Ср','Чт','Пт','Сб','Вс']" :key="label" class="tris-focus-weekday">{{ label }}</span>
                        <template v-for="(cell,i) in calendarCells" :key="cell?.date ?? 'blank:'+i">
                            <span v-if="!cell"></span>
                            <a v-else :href="snapshot.focus.calendar_url+'?month='+cell.date.slice(0,7)+'&day='+cell.date" @click="go($event,$event.currentTarget.getAttribute('href'))" :class="[cell.state,{'current':cell.date===snapshot.date}]" :aria-label="cell.date+' — '+(stateLabels[cell.state]??'График неизвестен')" :aria-current="cell.date===snapshot.date?'date':undefined">{{ Number(cell.date.slice(-2)) }}<i v-if="cell.pending"></i></a>
                        </template>
                    </div>
                    <a class="tris-focus-calendar-link" :href="snapshot.focus.calendar_url" @click="go($event,snapshot.focus.calendar_url)">Открыть календарь</a>
                </template>
            </template>
        </div>
    </section>
    </div>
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
.tris-pulse-date-meta { text-align: right; font-size: 16px; line-height: 1.25; color: var(--pulse-muted); }
.tris-pulse-date-meta span { display: block; text-transform: capitalize; }
.tris-pulse-date-meta span:first-child { color: var(--pulse-ink); font-weight: 500; }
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

.tris-focus-frame {--focus-safe-top:env(safe-area-inset-top,0px);position:relative;height:100%;min-height:0;overflow:hidden;background:var(--tris-background,#F5F5F5);color:var(--tris-text,#2A1F1A);font-family:"Manrope","Akt",sans-serif;font-synthesis:none}
.tris-pulse-mobile {position:absolute;inset:0 0 58%;overflow:auto;overscroll-behavior:contain;padding: max(30px,env(safe-area-inset-top,0px)) 12px 18px;transition:bottom 250ms cubic-bezier(.22,.61,.36,1);--pulse-ink:#111111;--pulse-muted:#858585;font-family:"Manrope","Akt",sans-serif}
.tris-pulse-mobile .tris-pulse-date {margin-bottom:24px;align-items:flex-start}
.tris-pulse-mobile .tris-pulse-day {font-size:clamp(36px,9.4vw,44px);font-weight:600;line-height:1;letter-spacing:-.045em}
.tris-pulse-mobile .tris-pulse-mascot-slot {width:8px;flex-basis:8px;height:8px;margin-top:10px}
.tris-pulse-mobile .tris-pulse-date-meta {font-size:13px;line-height:1.4}
.tris-pulse-mobile .tris-pulse-copy {font-size:clamp(18px,4.85vw,22px);line-height:1.27;letter-spacing:-.035em;font-weight:500}
.tris-pulse-mobile .tris-pulse-accent {font-weight:500}
.tris-pulse-avatar {display:inline-block;width:1em;height:1em;object-fit:cover;border-radius:50%;vertical-align:-.13em;margin-inline:0 .12em}
.tris-focus-panel {position:absolute;inset:42% 0 0;display:flex;flex-direction:column;min-height:0;background:white;border-radius:26px 26px 0 0;overflow:hidden;transition:top 250ms cubic-bezier(.22,.61,.36,1)}
.tris-focus-panel.is-dragging {transition:none}
.tris-focus-frame:has(.is-dragging) .tris-pulse-mobile {transition:none}
.tris-focus-panel-header {position:relative;display:flex;align-items:center;flex:none;touch-action:none;padding:8px 12px 0;user-select:none;min-height:44px}
.tris-focus-handle {position:absolute;right:8px;top:0;width:44px;height:44px;display:grid;place-items:center;background:transparent;border:0;cursor:pointer;color:#858585;touch-action:none}
.tris-focus-handle svg {width:18px;height:18px}.tris-focus-handle:has(svg) span{display:none}
.tris-focus-handle span {width:20px;height:3px;background:#D8D8D8;border-radius:999px}
.tris-focus-tabs {display:flex;gap:8px;align-items:center;padding-right:44px}
.tris-focus-tabs button {padding:4px 0;border:0;background:none;color:#858585;font-size:14px;font-weight:500;line-height:1.4;cursor:pointer}
.tris-focus-tabs button.active {color:#161616;text-decoration:underline;text-underline-offset:4px;text-decoration-thickness:1px}
.tris-focus-panel-content {min-height:0;flex:1;overflow:auto;overscroll-behavior:contain;padding:0 12px calc(76px + var(--tris-dock-bottom,40px));scrollbar-width:none}
.tris-focus-task {display:flex;align-items:center;gap:8px;min-height:42px;border-bottom:1px dashed #A2A2A2;font-size:14px}
.tris-focus-task-mark {flex:0 0 26px;width:26px;height:42px;display:grid;place-items:center;background:none;border:0;color:#262626;cursor:pointer}
.tris-focus-shared-icon {display:inline-grid;place-items:center;vertical-align:-.15em;color:inherit}.tris-focus-shared-icon :deep(svg){width:100%;height:100%;display:block}.tris-focus-task-mark .tris-focus-shared-icon{width:21px;height:21px}.tris-pulse-mobile .tris-focus-shared-icon{width:.9em;height:.9em}
.tris-focus-task-mark:disabled {opacity:.6}
.tris-focus-task.overdue .tris-focus-task-mark {color:#B8862F}
.tris-focus-task.done .tris-focus-task-mark {color:#858585}
.tris-focus-task-title {min-width:0;flex:1;text-decoration:none;color:inherit;overflow-wrap:anywhere}
.tris-focus-task.done .tris-focus-task-title {color:#858585;text-decoration:line-through}
.tris-focus-task time {flex:none;font-size:12px;font-variant-numeric:tabular-nums;color:#858585}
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
</style>
