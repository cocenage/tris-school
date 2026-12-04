<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    items: { type: Array, default: () => [] },
    modelValue: { type: [String, Number, null], default: null },
    label: { type: String, required: true },
    placeholder: { type: String, default: 'Поиск…' },
    disabled: { type: Boolean, default: false },
    id: { type: String, required: true },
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
    return props.items.filter(item => !term || String(item.name ?? '').toLocaleLowerCase('ru').includes(term));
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
    // Open the list without forcing the software keyboard; search is optional.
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
        <label :for="id" class="block text-[13px] font-medium text-[#777]">{{ label }}</label>
        <button :id="id" ref="trigger" type="button" :disabled="disabled" :aria-expanded="open" aria-haspopup="dialog"
            class="mt-2 flex min-h-14 w-full items-center gap-3 rounded-2xl bg-[#F5F5F5] px-3 text-left disabled:opacity-50" @click="startSearch">
            <img v-if="selected?.thumbnail" :src="selected.thumbnail" alt="" class="size-9 shrink-0 rounded-full object-cover">
            <span v-else-if="selected && selected.id !== ''" class="grid size-9 shrink-0 place-items-center rounded-full bg-[#EAEAEA] text-xs font-semibold text-[#777]">{{ selected.name.slice(0, 1) }}</span>
            <span class="min-w-0 flex-1 break-words text-[15px]" :class="selected ? 'text-[#2A1F1A]' : 'text-[#999]'">{{ selected?.name || placeholder }}</span>
            <svg class="size-5 shrink-0 text-[#777]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
        </button>
        <Teleport to="body">
            <div v-if="open" role="dialog" aria-modal="true" :aria-label="label" :style="viewportStyle"
                class="focus-selection fixed inset-x-0 z-[1000] mx-auto flex w-full max-w-[768px] flex-col overflow-hidden bg-white text-[#2A1F1A]" @keydown.esc.prevent.stop="close()">
                <header class="shrink-0 px-5 pb-3 pt-[max(16px,env(safe-area-inset-top))]">
                    <div class="mb-4 flex items-center gap-3">
                        <button type="button" class="grid size-11 shrink-0 place-items-center rounded-full bg-[#F5F5F5]" aria-label="Назад к контролю" @click="close()">
                            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m12 19-7-7 7-7M5 12h14"/></svg>
                        </button>
                        <h2 class="min-w-0 flex-1 text-[24px] font-semibold tracking-tight">{{ label }}</h2>
                    </div>
                    <div class="flex min-h-12 items-center gap-2 rounded-full bg-[#F5F5F5] px-4">
                        <svg class="size-5 shrink-0 text-[#777]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m16 16 5 5"/></svg>
                        <input :id="id + '-search'" ref="search" v-model="query" type="search" autocomplete="off" placeholder="Поиск" role="combobox"
                            aria-autocomplete="list" aria-expanded="true" :aria-controls="id + '-options'" :aria-activedescendant="filtered.length ? id + '-option-' + activeIndex : undefined"
                            class="min-w-0 flex-1 border-0 bg-transparent py-3 text-base outline-none focus:ring-0" @input="activeIndex = 0" @keydown="keydown">
                        <button v-if="query" type="button" class="size-8 shrink-0 rounded-full text-[#777]" aria-label="Очистить поиск" @click="query = ''; activeIndex = 0; search?.focus()">✕</button>
                    </div>
                </header>
                <div :id="id + '-options'" role="listbox" class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 pb-[max(16px,env(safe-area-inset-bottom))]">
                    <button v-for="(item,index) in filtered" :id="id + '-option-' + index" :key="item.id" type="button" role="option"
                        :aria-selected="String(item.id) === String(modelValue)" class="flex min-h-16 w-full items-center gap-3 border-b border-[#F0F0F0] px-1 py-3 text-left last:border-0"
                        @click="choose(item)">
                        <img v-if="item.thumbnail" :src="item.thumbnail" alt="" class="size-10 shrink-0 rounded-full object-cover">
                        <span v-else-if="item.id !== ''" class="grid size-10 shrink-0 place-items-center rounded-full bg-[#F5F5F5] text-sm font-medium text-[#777]">{{ item.name.slice(0, 1) }}</span>
                        <span class="min-w-0 flex-1 break-words text-[15px] font-medium">{{ item.name }}</span>
                        <span v-if="String(item.id) === String(modelValue)" class="text-[#518061]" aria-hidden="true">✓</span>
                    </button>
                    <div v-if="!filtered.length" class="py-12 text-center">
                        <p class="text-[15px] font-medium">Ничего не найдено</p>
                        <p class="mt-1 text-sm text-[#777]">Попробуйте изменить запрос.</p>
                    </div>
                </div>
            </div>
        </Teleport>
    </div>
</template>
<style scoped>
.focus-selection { font-family: "Manrope", "Akt", sans-serif; }
</style>
