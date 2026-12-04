<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    items: { type: Array, default: () => [] },
    modelValue: { type: [String, Number, null], default: null },
    label: { type: String, required: true },
    placeholder: { type: String, default: 'Поиск…' },
    disabled: { type: Boolean, default: false },
    id: { type: String, required: true },
    kind: { type: String, default: 'person' },
    compact: { type: Boolean, default: false },
    error: { type: String, default: '' },
});
const emit = defineEmits(['select']);
const trigger = ref(null);
const search = ref(null);
const query = ref('');
const open = ref(false);
const activeIndex = ref(0);
const viewportStyle = ref({});
const selected = computed(() => props.items.find(item => String(item.id) === String(props.modelValue)));
const filtered = computed(() => {
    const term = query.value.trim().toLocaleLowerCase('ru');
    const items = props.items.filter(item => !term || String(item.name ?? '').toLocaleLowerCase('ru').includes(term));
    return !term && selected.value ? [selected.value, ...items.filter(item => item !== selected.value)] : items;
});
function measure() {
    const v = window.visualViewport;
    viewportStyle.value = { height: (v?.height ?? window.innerHeight) + 'px', top: (v?.offsetTop ?? 0) + 'px' };
}
function startSearch() {
    if (props.disabled || open.value) return;
    query.value = '';
    activeIndex.value = 0;
    measure();
    open.value = true;
    const input = search.value;
    if (input) {
        const panel = input.closest('[data-focus-selection]');
        if (panel) panel.style.display = '';
        input.focus({ preventScroll: true });
    }
    void nextTick(() => {
        if (open.value && document.activeElement !== search.value) search.value?.focus({ preventScroll: true });
        measure();
    });
}
function close(restoreFocus = true) {
    search.value?.blur();
    open.value = false;
    query.value = '';
    if (restoreFocus) void nextTick(() => trigger.value?.focus({ preventScroll: true }));
}
function choose(item) {
    emit('select', item.id);
    close();
}
function keydown(event) {
    if (event.key === 'Escape') { event.preventDefault(); close(); return; }
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        activeIndex.value = Math.max(0, Math.min(filtered.value.length - 1, activeIndex.value + (event.key === 'ArrowDown' ? 1 : -1)));
        document.getElementById(props.id + '-option-' + activeIndex.value)?.scrollIntoView({ block: 'nearest' });
    } else if (event.key === 'Enter' && filtered.value[activeIndex.value]) {
        event.preventDefault();
        choose(filtered.value[activeIndex.value]);
    }
}
watch(() => props.disabled, disabled => { if (disabled && open.value) close(false); });
onMounted(() => {
    window.addEventListener('resize', measure);
    window.visualViewport?.addEventListener('resize', measure);
    window.visualViewport?.addEventListener('scroll', measure);
});
onBeforeUnmount(() => {
    window.removeEventListener('resize', measure);
    window.visualViewport?.removeEventListener('resize', measure);
    window.visualViewport?.removeEventListener('scroll', measure);
});
</script>

<template>
    <div>
        <button :id="id" ref="trigger" type="button" :disabled="disabled" :aria-expanded="open" aria-haspopup="dialog" :aria-invalid="Boolean(error)" :data-focus-setup-error="error ? '' : undefined"
            class="flex w-full items-center gap-3 rounded-[18px] text-left disabled:opacity-50"
            :class="[compact ? 'min-h-[64px] px-3 py-2' : 'min-h-[80px] px-3 py-3', error ? 'focus-select-invalid' : '']" @click="startSearch">
            <div class="grid shrink-0 place-items-center overflow-hidden bg-[#F5F5F5] text-[#777]"
                :class="[compact ? 'size-9' : 'size-12', kind === 'apartment' ? 'rounded-[16px]' : 'rounded-full']">
                <img v-if="selected?.thumbnail" :src="selected.thumbnail" alt="" class="size-full object-cover">
                <span v-else-if="selected && selected.id !== '' && kind === 'person'" class="text-[17px] font-medium">{{ selected.name.slice(0, 1) }}</span>
                <svg v-else-if="kind === 'apartment'" class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 10 9-7 9 7v10H3z"/><path d="M9 20v-6h6v6"/></svg>
                <svg v-else class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M4.5 20v-1a7.5 7.5 0 0 1 15 0v1"/></svg>
            </div>
            <span class="min-w-0 flex-1">
                <span class="block text-[12px] leading-5 text-[#777]">{{ label }}</span>
                <span class="block break-words text-[15px] leading-snug font-medium" :class="error ? 'text-[#C53B32]' : selected && selected.id !== '' ? 'text-[#2A1F1A]' : 'text-[#777]'">{{ error || selected?.name || placeholder }}</span>
            </span>
            <svg class="size-[18px] shrink-0 text-[#999]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
        </button>
        <Teleport to="body">
            <div v-show="open" data-focus-selection role="dialog" aria-modal="true" :aria-label="label" :style="viewportStyle"
                class="focus-selection fixed inset-x-0 z-[1000] mx-auto flex w-full max-w-[768px] flex-col overflow-hidden bg-white text-[#2A1F1A]" @keydown.esc.prevent.stop="close()">
                <header class="shrink-0 px-5 pb-3 pt-[max(16px,env(safe-area-inset-top))]">
                    <div class="flex min-h-12 items-center gap-2 rounded-full bg-[#F5F5F5] px-4">
                        <svg class="size-5 shrink-0 text-[#777]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m16 16 5 5"/></svg>
                        <input :id="id + '-search'" ref="search" v-model="query" type="search" autocomplete="off" enterkeyhint="search" placeholder="Поиск" :aria-label="'Поиск: ' + label" role="combobox"
                            aria-autocomplete="list" aria-expanded="true" :aria-controls="id + '-options'" :aria-activedescendant="filtered.length ? id + '-option-' + activeIndex : undefined"
                            class="min-w-0 flex-1 border-0 bg-transparent py-3 text-base outline-none focus:ring-0" @input="activeIndex = 0" @keydown="keydown">
                        <button v-if="query" type="button" class="size-8 shrink-0 rounded-full text-[#777]" aria-label="Очистить поиск" @click="query = ''; activeIndex = 0; search?.focus()">✕</button>
                    </div>
                </header>
                <div :id="id + '-options'" role="listbox" class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 pb-[max(16px,env(safe-area-inset-bottom))]">
                    <button v-for="(item,index) in filtered" :id="id + '-option-' + index" :key="item.id" type="button" role="option"
                        :aria-selected="String(item.id) === String(modelValue)" class="flex min-h-16 w-full items-center gap-3 rounded-[18px] px-3 py-2 text-left"
                        :class="String(item.id) === String(modelValue) ? 'bg-[#F5F5F5]' : 'hover:bg-[#FAFAFA]'"
                        @click="choose(item)">
                        <img v-if="item.thumbnail" :src="item.thumbnail" alt="" class="size-10 shrink-0 object-cover" :class="kind === 'apartment' ? 'rounded-xl' : 'rounded-full'">
                        <span v-else-if="item.id !== ''" class="grid size-10 shrink-0 place-items-center rounded-full bg-[#F5F5F5] text-sm font-medium text-[#777]">{{ item.name.slice(0, 1) }}</span>
                        <span class="min-w-0 flex-1 break-words text-[15px] font-medium">{{ item.name }}</span>
                        <svg v-if="String(item.id) === String(modelValue)" class="size-5 shrink-0 text-[#2A1F1A]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m4.5 12.75 6 6 9-13.5"/></svg>
                    </button>
                    <div v-if="!filtered.length" class="py-12 text-center">
                        <p class="text-[15px] font-medium">Ничего не найдено</p>
                        <p class="mt-1 text-sm text-[#777]">Попробуйте изменить запрос.</p>
                    </div>
                </div>
                <div class="flex shrink-0 justify-center px-4 pt-2 pb-[max(12px,env(safe-area-inset-bottom))]">
                    <button type="button" class="grid size-[50px] place-items-center rounded-full bg-transparent text-[#2A1F1A]" aria-label="Закрыть" @click="close()"><svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
                </div>
            </div>
        </Teleport>
    </div>
</template>
<style scoped>
.focus-selection { font-family: "Manrope", "Akt", sans-serif; }
.focus-select-invalid { box-shadow: inset 0 0 0 1px #C53B32; background: #FFF7F6; }
</style>
