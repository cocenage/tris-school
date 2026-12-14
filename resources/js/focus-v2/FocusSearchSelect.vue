<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    items: { type: Array, default: () => [] },
    modelValue: { type: [String, Number, Array, null], default: null },
    multiple: { type: Boolean, default: false },
    label: { type: String, required: true },
    placeholder: { type: String, default: 'Поиск…' },
    disabled: { type: Boolean, default: false },
    id: { type: String, required: true },
    kind: { type: String, default: 'person' },
    compact: { type: Boolean, default: false },
    error: { type: String, default: '' },
    profileHref: { type: String, default: '' },
});
const emit = defineEmits(['select', 'profile']);
const trigger = ref(null);
const search = ref(null);
const query = ref('');
const open = ref(false);
const activeIndex = ref(0);
const draftIds = ref([]);
const committedIds = computed(() => Array.isArray(props.modelValue) ? props.modelValue.map(String) : []);
const chosenItems = computed(() => props.items.filter(item => committedIds.value.includes(String(item.id))));
const displayName = computed(() => props.multiple ? (chosenItems.value.map(item => item.name).join(', ') || props.placeholder) : (selected.value?.name || props.placeholder));
function isChosen(item) { return props.multiple ? draftIds.value.includes(String(item.id)) : String(item.id) === String(props.modelValue); }
const panel = ref(null);
const optionsList = ref(null);
let viewportFrame = 0;
let lastViewport = '';
let revealFrame = 0;
const selected = computed(() => props.items.find(item => String(item.id) === String(props.modelValue)));
const filtered = computed(() => {
    const term = query.value.trim().toLocaleLowerCase('ru');
    const items = props.items.filter(item => !term || `${item.name ?? ''} ${item.searchText ?? ''}`.toLocaleLowerCase('ru').includes(term));
    if (props.multiple) return items;
    return !term && selected.value ? [selected.value, ...items.filter(item => item !== selected.value)] : items;
});
function measure() {
    if (!open.value || !panel.value) return;
    const v = window.visualViewport;
    // adjustResize already changes innerHeight; do not subtract the IME twice.
    const height = Math.round(Math.min(window.innerHeight, v?.height ?? window.innerHeight));
    const top = Math.round(Math.max(0, Math.min(v?.offsetTop ?? 0, window.innerHeight - height)));
    const geometry = top + ':' + height;
    if (geometry === lastViewport) return;
    lastViewport = geometry;
    panel.value.style.top = top + 'px';
    panel.value.style.height = height + 'px';
}
function scheduleMeasure() {
    if (!open.value || viewportFrame) return;
    viewportFrame = requestAnimationFrame(() => {
        viewportFrame = 0;
        measure();
    });
}
function startSearch() {
    if (props.disabled || open.value || !panel.value || !search.value) return;
    query.value = '';
    activeIndex.value = 0;
    draftIds.value = [...committedIds.value];
    open.value = true;
    lastViewport = '';
    // Show and size the mounted panel before focusing, in the original tap.
    // A second asynchronous focus can reopen the software keyboard on iOS/Android.
    panel.value.style.display = '';
    panel.value.classList.remove('selection-visible');
    measure();
    if (optionsList.value) optionsList.value.scrollTop = 0;
    search.value.focus({ preventScroll: true });
    revealFrame = requestAnimationFrame(() => { revealFrame = 0; if (open.value) panel.value?.classList.add('selection-visible'); });
}
function close(restoreFocus = true) {
    if (!open.value) return;
    open.value = false;
    if (revealFrame) cancelAnimationFrame(revealFrame);
    revealFrame = 0;
    panel.value?.classList.remove('selection-visible');
    if (viewportFrame) cancelAnimationFrame(viewportFrame);
    viewportFrame = 0;
    if (document.activeElement && panel.value?.contains(document.activeElement)) {
        document.activeElement.blur();
    }
    query.value = '';
    // Keyboard users get focus back. Touch users must not refocus the
    // underlying page while the native keyboard is still animating closed.
    if (restoreFocus) void nextTick(() => {
        if (!open.value && !props.disabled) trigger.value?.focus({ preventScroll: true });
    });
}
function choose(item, restoreFocus = true) {
    if (props.multiple) {
        const id = String(item.id);
        draftIds.value = draftIds.value.includes(id) ? draftIds.value.filter(value => value !== id) : [...draftIds.value, id];
        return;
    }
    close(restoreFocus);
    emit('select', item.id);
}
function confirmSelection(restoreFocus = true) {
    const ids = [...draftIds.value];
    close(restoreFocus);
    emit('select', ids);
}
function clearSearch() {
    query.value = '';
    activeIndex.value = 0;
    if (document.activeElement !== search.value) search.value?.focus({ preventScroll: true });
}
function keydown(event) {
    if (event.key === 'Escape') { event.preventDefault(); close(); return; }
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        activeIndex.value = Math.max(0, Math.min(filtered.value.length - 1, activeIndex.value + (event.key === 'ArrowDown' ? 1 : -1)));
        const option = document.getElementById(props.id + '-option-' + activeIndex.value);
        const list = optionsList.value;
        if (option && list) {
            const rect = option.getBoundingClientRect();
            const bounds = list.getBoundingClientRect();
            if (rect.top < bounds.top) list.scrollTop -= bounds.top - rect.top;
            else if (rect.bottom > bounds.bottom - 64) list.scrollTop += rect.bottom - bounds.bottom + 64;
        }
    } else if (event.key === 'Enter' && filtered.value[activeIndex.value]) {
        event.preventDefault();
        choose(filtered.value[activeIndex.value]);
    }
}
watch(() => props.disabled, disabled => { if (disabled && open.value) close(false); });
onMounted(() => {
    window.addEventListener('resize', scheduleMeasure);
    window.visualViewport?.addEventListener('resize', scheduleMeasure);
    window.visualViewport?.addEventListener('scroll', scheduleMeasure);
});
onBeforeUnmount(() => {
    if (revealFrame) cancelAnimationFrame(revealFrame);
    if (viewportFrame) cancelAnimationFrame(viewportFrame);
    window.removeEventListener('resize', scheduleMeasure);
    window.visualViewport?.removeEventListener('resize', scheduleMeasure);
    window.visualViewport?.removeEventListener('scroll', scheduleMeasure);
});
</script>

<template>
    <div class="focus-select-field" :class="{'has-profile-link':profileHref}">
        <a v-if="profileHref" :href="profileHref" class="focus-select-profile-avatar" :aria-label="'Открыть профиль: '+(selected?.name || '')" @click="emit('profile',$event,profileHref)">
            <img v-if="selected?.thumbnail" :src="selected.thumbnail" alt="" class="size-full object-cover">
            <span v-else>{{ selected?.name?.slice(0,1) || '•' }}</span>
        </a>
        <button :id="id" ref="trigger" type="button" :disabled="disabled" :aria-expanded="open" aria-haspopup="dialog" :aria-invalid="Boolean(error)" :data-focus-setup-error="error ? '' : undefined"
            class="flex w-full items-center gap-3 rounded-[18px] text-left disabled:opacity-50"
            :class="[compact ? 'min-h-[64px] px-3 py-2' : 'min-h-[80px] px-3 py-3', error ? 'focus-select-invalid' : '']" @click="startSearch">
            <div v-if="!profileHref" class="grid shrink-0 place-items-center overflow-hidden bg-[#F5F5F5] text-[#777]"
                :class="[compact ? 'size-9' : 'size-12', kind === 'apartment' ? 'rounded-[16px]' : 'rounded-full']">
                <img v-if="selected?.thumbnail" :src="selected.thumbnail" alt="" class="size-full object-cover">
                <span v-else-if="selected && selected.id !== '' && kind === 'person'" class="text-[17px] font-medium">{{ selected.name.slice(0, 1) }}</span>
                <svg v-else-if="kind === 'control'" class="size-6" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="4" y="4" width="16" height="18" rx="3" fill="#B5B5B5"/><rect x="8" y="2" width="8" height="5" rx="2" fill="#222"/><path d="m8 14 2.5 2.5L16 11" stroke="#222" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                <svg v-else-if="kind === 'apartment'" class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 10 9-7 9 7v10H3z"/><path d="M9 20v-6h6v6"/></svg>
                <svg v-else class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M4.5 20v-1a7.5 7.5 0 0 1 15 0v1"/></svg>
            </div>
            <span class="min-w-0 flex-1">
                <span class="block text-[12px] leading-5 text-[#777]">{{ label }}</span>
                <span class="block break-words text-[15px] leading-snug font-medium" :class="error ? 'text-[#C53B32]' : (multiple ? chosenItems.length > 0 : selected && selected.id !== '') ? 'text-[#2A1F1A]' : 'text-[#777]'">{{ error || displayName }}</span>
            </span>
            <svg class="size-[18px] shrink-0 text-[#999]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
        </button>
        <Teleport to="body">
            <div v-show="open" ref="panel" data-focus-selection role="dialog" aria-modal="true" :aria-label="label"
                class="focus-selection fixed inset-x-0 z-[1000] mx-auto flex w-full max-w-[768px] flex-col overflow-hidden bg-white text-[#2A1F1A]" @keydown.esc.prevent.stop="close()">
                <header class="shrink-0 px-5 pb-3 pt-[max(42px,calc(env(safe-area-inset-top)+10px))]">
                    <div class="flex min-h-12 items-center gap-2 rounded-full bg-[#F5F5F5] px-4">
                        <svg class="size-5 shrink-0 text-[#777]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m16 16 5 5"/></svg>
                        <input :id="id + '-search'" ref="search" v-model="query" type="search" autocomplete="off" enterkeyhint="search" placeholder="Поиск" :aria-label="'Поиск: ' + label" role="combobox"
                            aria-autocomplete="list" aria-expanded="true" :aria-controls="id + '-options'" :aria-activedescendant="filtered.length ? id + '-option-' + activeIndex : undefined"
                            class="focus-search-input min-w-0 flex-1 border-0 bg-transparent py-3 text-base outline-none focus:ring-0" @input="activeIndex = 0" @keydown="keydown">
                        <button v-if="query" type="button" class="grid size-8 shrink-0 place-items-center rounded-full bg-[#E4E4E4] text-[#777]" aria-label="Очистить поиск" @mousedown.prevent @click="clearSearch"><svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
                    </div>
                </header>
                <div :id="id + '-options'" ref="optionsList" role="listbox" :aria-multiselectable="multiple || undefined" class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 pb-[calc(72px+env(safe-area-inset-bottom))]">
                    <button v-for="(item,index) in filtered" :id="id + '-option-' + index" :key="item.id" type="button" role="option"
                        :aria-selected="isChosen(item)" class="flex min-h-16 w-full items-center gap-3 rounded-[18px] px-3 py-2 text-left"
                        :class="isChosen(item) ? 'bg-[#F5F5F5]' : 'hover:bg-[#FAFAFA]'"
                        @mousedown.prevent @click="choose(item, $event.detail === 0)">
                        <img v-if="item.thumbnail" :src="item.thumbnail" alt="" class="size-10 shrink-0 object-cover" :class="kind === 'apartment' ? 'rounded-xl' : 'rounded-full'">
                        <span v-else-if="kind === 'control'" class="grid size-10 shrink-0 place-items-center rounded-full bg-[#F5F5F5]"><svg class="size-6" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="4" y="4" width="16" height="18" rx="3" fill="#B5B5B5"/><rect x="8" y="2" width="8" height="5" rx="2" fill="#222"/><path d="m8 14 2.5 2.5L16 11" stroke="#222" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                        <span v-else-if="item.id !== ''" class="grid size-10 shrink-0 place-items-center rounded-full bg-[#F5F5F5] text-sm font-medium text-[#777]">{{ item.name.slice(0, 1) }}</span>
                        <span class="min-w-0 flex-1 break-words text-[15px] font-medium">{{ item.name }}</span>
                        <svg v-if="isChosen(item)" class="size-5 shrink-0 text-[#2A1F1A]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg>
                    </button>
                    <div v-if="!filtered.length" class="py-12 text-center">
                        <p class="text-[15px] font-medium">Ничего не найдено</p>
                        <p class="mt-1 text-sm text-[#777]">Попробуйте изменить запрос.</p>
                    </div>
                </div>
                <div v-if="multiple" class="pointer-events-none absolute inset-x-0 bottom-[max(12px,env(safe-area-inset-bottom))] flex items-center justify-between gap-3 bg-white/95 px-5 py-1">
                    <button type="button" class="pointer-events-auto grid size-[50px] place-items-center rounded-full bg-[#F5F5F5]" aria-label="Отменить выбор" @mousedown.prevent @click="close($event.detail === 0)"><svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
                    <button type="button" class="pointer-events-auto tris-action-primary min-h-[50px] rounded-full bg-[#D5E9FF] px-5 text-[15px] font-semibold text-[#183C61]" @mousedown.prevent @click="confirmSelection($event.detail === 0)">Готово<span v-if="draftIds.length"> · {{ draftIds.length }}</span></button>
                </div>
                <div v-else class="pointer-events-none absolute inset-x-0 bottom-[max(12px,env(safe-area-inset-bottom))] flex justify-center">
                    <button type="button" class="pointer-events-auto grid h-[50px] w-[56px] place-items-center rounded-full bg-[#F5F5F5] text-[#2A1F1A]" aria-label="Закрыть" @mousedown.prevent @click="close($event.detail === 0)"><svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
                </div>
            </div>
        </Teleport>
    </div>
</template>
<style scoped>
.focus-selection { font-family: "Manrope", system-ui, sans-serif; top: 0; height: 100dvh; }
.focus-selection > header, .focus-selection > [role="listbox"] { opacity:0; transition:opacity 140ms ease-out; }
.focus-selection.selection-visible > header, .focus-selection.selection-visible > [role="listbox"] { opacity:1; }
@media(prefers-reduced-motion:reduce){.focus-selection > header,.focus-selection > [role="listbox"]{transition:none}}
.focus-selection input[type="search"]::-webkit-search-cancel-button { display: none; }
.focus-selection .focus-search-input:focus { outline: none; box-shadow: none; border: 0; }
.focus-select-field button.focus-select-invalid { box-shadow: inset 0 0 0 2px #C53B32; background: #FFF1F0; }
.focus-select-field.has-profile-link{display:flex;align-items:center;padding-left:12px;gap:12px}
.focus-select-field.has-profile-link>button{flex:1;min-width:0;padding-left:0}
.focus-select-profile-avatar{position:relative;display:grid;place-items:center;flex:none;width:36px;height:36px;border-radius:50%;background:#F5F5F5;color:#777;font-size:17px;font-weight:500;overflow:hidden;text-decoration:none}
.focus-select-profile-avatar:focus-visible{outline:2px solid #417850;outline-offset:3px}
</style>
