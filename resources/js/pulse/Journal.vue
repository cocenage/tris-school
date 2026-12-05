<script setup>
import { computed, onMounted, onBeforeUnmount, ref } from 'vue';

const props = defineProps({ endpoint: { type: String, required: true }, iconTemplates: { type: Object, default: () => ({}) }, updatesOnly: Boolean });
const dialog = ref(null), scroll = ref(null), mascot = ref(null);
const items = ref([]), before = ref(null), unread = ref(false), important = ref(false);
const today = ref(''), yesterday = ref(''), opened = ref(false), squashed = ref(false);
const loading = ref(false), error = ref(false), expanded = ref(null);
let timer, pressTimer, abort, disposed = false;
const groups = computed(() => {
    const result = [];
    for (const item of items.value) {
        let group = result[result.length - 1];
        if (!group || group.date !== item.date) {
            const label = item.date === today.value ? 'Сегодня' : item.date === yesterday.value ? 'Вчера' :
                new Intl.DateTimeFormat('ru-RU', { day: 'numeric', month: 'long', year: item.date.slice(0,4) === today.value.slice(0,4) ? undefined : 'numeric', timeZone: 'UTC' }).format(new Date(item.date + 'T12:00:00Z'));
            group = { date: item.date, label, entries: [] };
            result.push(group);
        }
        group.entries.push(item);
    }
    return result;
});
const iconPaths = {
    news: 'M3 9v6h4l11 5V4L7 9H3Zm4 6 2 5h3l-2-4m11-7v6',
    transport: 'M5 6a3 3 0 0 1 3-3h8a3 3 0 0 1 3 3v10a3 3 0 0 1-3 3H8a3 3 0 0 1-3-3V6Zm0 6h14m-11 7-2 2m10-2 2 2M8 15h1m6 0h1',
    academy: 'M12 5C9 3 5 3 3 4v15c3-1 6-1 9 1 3-2 6-2 9-1V4c-2-1-6-1-9 1Zm0 0v15',
    celebration: 'm4 20 4-13 9 9-13 4Zm6-13 4-4m2 6 4-4m-2 8 3-1',
};
function sharedIcon(type) { return props.iconTemplates[{ request:'request', control:'control', schedule:'calendar' }[type]]; }
async function load(append = false, summaryOnly = false) {
    if (disposed || loading.value || (append && !before.value)) return;
    loading.value = true; error.value = false;
    const controller = new AbortController(); abort = controller;
    const timeout = setTimeout(() => controller.abort(), 10000);
    try {
        const url = new URL(props.endpoint, location.origin);
        if (append) url.searchParams.set('before', before.value);
        if (props.updatesOnly) url.searchParams.set('type', 'academy');
        const response = await fetch(url, { credentials:'same-origin', headers:{Accept:'application/json'}, cache:'no-store', signal:controller.signal, redirect:'error' });
        if (!response.ok) throw Error('Journal unavailable');
        const data = await response.json();
        if (disposed) return;
        unread.value = !!data.unread; important.value = !!data.important;
        today.value = data.today; yesterday.value = data.yesterday;
        if (!summaryOnly || opened.value || !items.value.length) {
            items.value = append ? [...items.value, ...data.items.filter(item => !items.value.some(old => old.id === item.id))] : data.items;
            before.value = data.before;
        }
    } catch { if (!disposed) error.value = true; }
    finally { clearTimeout(timeout); if (abort === controller) abort = undefined; loading.value = false; }
}
function open() {
    if (opened.value || squashed.value) return;
    squashed.value = true;
    const delay = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 100;
    pressTimer = setTimeout(() => {
        squashed.value = false;
        if (disposed || !dialog.value) return;
        dialog.value.dispatchEvent(new CustomEvent('tris-sheet-open', { bubbles:true }));
        if (!dialog.value.open) dialog.value.showModal();
        opened.value = true;
        expanded.value = null;
        if (scroll.value) scroll.value.scrollTop = 0;
        load();
    }, delay);
}
function closed() { opened.value = false; mascot.value?.focus({preventScroll:true}); }
function more() {
    if (scroll.value && scroll.value.scrollHeight - scroll.value.scrollTop - scroll.value.clientHeight < 180) load(true);
}
function safeUrl(url) {
    if (typeof url !== 'string' || !url.startsWith('/') || url.startsWith('//') || url.includes('\\')) return null;
    try {
        const target = new URL(url, location.origin);
        return target.origin === location.origin ? target.pathname + target.search + target.hash : null;
    } catch { return null; }
}
async function activate(item) {
    const url = safeUrl(item.url);
    if (!url || props.updatesOnly) expanded.value = expanded.value === item.id ? null : item.id;
    if (!item.read) {
        try {
            const token = document.querySelector('meta[name="csrf-token"]')?.content;
            const response = await fetch(props.endpoint + '/' + item.id + '/read', { method:'POST', credentials:'same-origin', redirect:'error', headers:{Accept:'application/json','X-CSRF-TOKEN':token || ''} });
            if (response.ok) { item.read = true; if (!url || props.updatesOnly) load(false,true); }
        } catch { /* Leave unread until the server confirms the mark. */ }
    }
    if (url && !props.updatesOnly && !disposed) navigateTo(url);
}
function navigateTo(url) {
    const target = safeUrl(url);
    if (!target || disposed) return;
    dialog.value?.close();
    if (window.Livewire?.navigate) window.Livewire.navigate(target);
    else location.assign(target);
}
function refreshSummary() { if (!document.hidden && !opened.value) load(false,true); }
function notificationsChanged() { if (!document.hidden) load(false, !opened.value); }
onMounted(() => { load(); timer = setInterval(refreshSummary, 30000); document.addEventListener('visibilitychange', refreshSummary); window.addEventListener('online', refreshSummary); window.addEventListener('tris-notifications-changed', notificationsChanged); });
onBeforeUnmount(() => { disposed = true; clearInterval(timer); clearTimeout(pressTimer); abort?.abort(); document.removeEventListener('visibilitychange', refreshSummary); window.removeEventListener('online', refreshSummary); window.removeEventListener('tris-notifications-changed', notificationsChanged); });
</script>

<template>
    <div class="tris-journal-root" :class="{ 'tris-updates-root': updatesOnly }">
        <button v-if="updatesOnly" ref="mascot" type="button" class="tris-updates-trigger" :aria-expanded="opened" aria-haspopup="dialog" @click="open">
            <svg viewBox="0 0 24 24" width="24" height="24" fill="none" aria-hidden="true"><path d="M12 2a10 10 0 1 0 10 10A10 10 0 0 0 12 2Z" fill="#B5B5B5"/><path d="M12 5l1.7 5.3L19 12l-5.3 1.7L12 19l-1.7-5.3L5 12l5.3-1.7Z" fill="#222"/></svg>
            <span class="tris-updates-label">Что нового</span><span v-if="unread" class="tris-journal-unread" aria-label="Есть непрочитанные обновления"></span>
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="#999" stroke-width="2" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
        </button>
        <button v-else ref="mascot" type="button" class="tris-journal-mascot" :class="{squashed}" :aria-label="unread ? 'Журнал, есть непрочитанные события' : 'Открыть журнал'" :aria-expanded="opened" aria-haspopup="dialog" @click="open">
            <img :src="important ? '/images/mascot/journal-alert.webp' : '/images/mascot/journal-calm.webp'" alt="" draggable="false">
            <span v-if="unread && !important" class="tris-journal-mascot-unread" aria-hidden="true"></span>
        </button>
        <dialog ref="dialog" class="tris-mobile-bottom-sheet tris-journal-sheet" :aria-label="updatesOnly ? 'Что нового' : 'Журнал'" data-sheet-native-scroll @close="closed">
            <div class="tris-journal-handle" data-sheet-handle aria-hidden="true"><span></span></div>
            <header class="tris-journal-heading"><h2>{{ updatesOnly ? 'Что нового' : 'Журнал' }}</h2></header>
            <div ref="scroll" class="tris-journal-scroll" data-sheet-scroll @scroll.passive="more">
                <p v-if="error && !items.length" class="tris-journal-status">Не удалось загрузить журнал. <button type="button" @click="load()">Повторить</button></p>
                <p v-else-if="loading && !items.length" class="tris-journal-status" role="status">Загрузка…</p>
                <p v-else-if="!items.length" class="tris-journal-status">Пока ничего нового.</p>
                <section v-for="group in groups" :key="group.date" class="tris-journal-day">
                    <h3>{{ group.label }}</h3>
                    <div v-for="item in group.entries" :key="item.id">
                        <button type="button" class="tris-journal-row" :aria-expanded="item.url && !updatesOnly ? undefined : expanded === item.id" @click="activate(item)">
                            <span v-if="sharedIcon(item.type)" class="tris-journal-icon" aria-hidden="true" v-html="sharedIcon(item.type)"></span>
                            <svg v-else class="tris-journal-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="iconPaths[item.type] || iconPaths.news"/></svg>
                            <span class="tris-journal-text"><span class="tris-journal-title">{{ item.title }}</span><span class="tris-journal-body" :class="{expanded:expanded === item.id}">{{ item.body }}</span></span>
                            <span class="tris-journal-meta"><time>{{ item.time }}</time><span v-if="!item.read" class="tris-journal-unread" :class="{important:item.important}" aria-label="Непрочитанное"></span></span>
                        </button>
                        <div v-if="updatesOnly && expanded === item.id && safeUrl(item.url)" class="tris-updates-action"><button type="button" class="tris-action-primary" @click="navigateTo(item.url)">Открыть раздел</button></div>
                    </div>
                </section>
                <button v-if="before" type="button" class="tris-journal-more" :disabled="loading" @click="load(true)">{{ loading ? 'Загрузка…' : 'Показать ещё' }}</button>
                <p v-if="error && items.length" class="tris-journal-status">Не удалось обновить. <button type="button" @click="load()">Повторить</button></p>
            </div>
            <footer class="tris-journal-footer"><button type="button" data-sheet-close>Закрыть</button></footer>
        </dialog>
    </div>
</template>

<style scoped>
.tris-journal-root{flex:none;display:flex;align-items:center;pointer-events:auto}
.tris-updates-root{width:100%}
.tris-updates-trigger{display:flex;align-items:center;gap:12px;width:100%;min-height:60px;padding:16px 0;border:0;background:none;color:inherit;text-align:left;font:inherit;font-size:15px;cursor:pointer}
.tris-updates-label{flex:1;min-width:0}
.tris-updates-action{padding:0 0 12px 36px}
.tris-journal-mascot{position:relative;display:grid;place-items:center;width:48px;height:48px;min-width:44px;background:none;border:0;padding:0;cursor:pointer;touch-action:manipulation;transform-origin:center 85%;transition:transform 140ms cubic-bezier(.2,.8,.25,1.35)}
.tris-journal-mascot-unread{position:absolute;right:2px;top:3px;width:5px;height:5px;border-radius:50%;background:#222}
.tris-journal-mascot img{display:block;width:40px;height:40px;object-fit:contain;pointer-events:none}
.tris-journal-mascot:active,.tris-journal-mascot.squashed{transform:scale(1.09,.82);transition:transform 100ms ease-out}
.tris-journal-mascot:focus-visible{outline:2px solid #222;outline-offset:3px;border-radius:10px}
.tris-journal-sheet{position:fixed;inset:auto 0 0;margin:0 auto;width:100%;max-width:768px;max-height:90dvh;height:90dvh;border:0;border-radius:28px 28px 0 0;padding:0;background:#fff;color:#2a1f1a;font-family:"Manrope",system-ui,sans-serif;box-shadow:none;overflow:hidden}
.tris-journal-sheet[open]{display:flex;flex-direction:column}
.tris-journal-handle{height:32px;flex:none;display:grid;place-items:center;touch-action:none;cursor:grab}
.tris-journal-handle span{height:4px;width:36px;border-radius:4px;background:#d0d0d0}
.tris-journal-heading{padding:0 20px 10px;flex:none}
.tris-journal-heading h2{margin:0;font-size:32px;font-weight:600;line-height:1.2;letter-spacing:-.045em}
.tris-journal-scroll{flex:1;min-height:0;overflow-y:auto;overscroll-behavior:contain;padding:0 20px 16px}
.tris-journal-day h3{margin:18px 0 8px;font-size:14px;line-height:1.3;font-weight:500;color:#858585}
.tris-journal-row{width:100%;display:flex;align-items:flex-start;gap:12px;padding:13px 0;background:none;border:0;text-align:left;font:inherit;color:inherit;cursor:pointer}
.tris-journal-row:active{opacity:.6}
.tris-journal-icon{width:24px;height:24px;flex:none;color:#222;display:grid;place-items:center}
.tris-journal-icon :deep(svg){display:block;width:24px;height:24px}
.tris-journal-text{min-width:0;flex:1;display:grid;gap:4px}
.tris-journal-title{font-size:16px;font-weight:600;line-height:1.25;letter-spacing:-.025em;overflow-wrap:anywhere}
.tris-journal-body{font-size:14px;line-height:1.45;font-weight:400;color:#858585;white-space:pre-wrap;overflow-wrap:anywhere;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.tris-journal-body.expanded{display:block;overflow:visible}
.tris-journal-meta{display:grid;justify-items:end;gap:7px;flex:none;padding-top:2px;font-size:12px;color:#858585;font-variant-numeric:tabular-nums}
.tris-journal-unread{width:5px;height:5px;background:#252525;border-radius:50%}
.tris-journal-unread.important{background:#e34343}
.tris-journal-status{font-size:14px;color:#858585;padding:20px 0}
.tris-journal-status button,.tris-journal-more{background:none;border:0;color:#222;font:inherit;text-decoration:underline;cursor:pointer}
.tris-journal-more{display:block;margin:20px auto;font-size:14px}
.tris-journal-footer{flex:none;padding:12px 20px max(16px,env(safe-area-inset-bottom));background:#fff;text-align:center}
.tris-journal-footer button{font:600 16px/1.3 "Manrope",system-ui,sans-serif;padding:12px 30px;background:none;border:0;color:#2a1f1a;cursor:pointer}
@media(prefers-reduced-motion:reduce){.tris-journal-mascot{transition:none}.tris-journal-mascot:active,.tris-journal-mascot.squashed{transform:none}}
</style>
