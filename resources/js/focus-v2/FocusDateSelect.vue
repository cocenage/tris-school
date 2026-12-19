<script setup>
import { computed, ref, nextTick } from 'vue';
const props = defineProps({
    id: { type: String, required: true },
    label: { type: String, required: true },
    modelValue: { type: String, default: '' },
    error: { type: String, default: '' },
    nativePicker: Boolean,
    maxDate: { type: String, default: '' },
    disabled: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue', 'change']);
const dialog = ref(null);
const trigger = ref(null);
const year = ref(2000);
const month = ref(0);
const weekdays = ['Пн','Вт','Ср','Чт','Пт','Сб','Вс'];
function dateKey(y, m, d) { return String(y).padStart(4,'0') + '-' + String(m + 1).padStart(2,'0') + '-' + String(d).padStart(2,'0'); }
function localDate(value) {
    const parts = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value ?? '');
    return parts ? new Date(Number(parts[1]), Number(parts[2]) - 1, Number(parts[3]), 12) : new Date();
}
const monthLabel = computed(() => new Intl.DateTimeFormat('ru-RU', { month: 'long', year: 'numeric' }).format(new Date(year.value, month.value, 1)));
const display = computed(() => props.modelValue ? props.modelValue.split('-').reverse().join('.') : 'Выбрать дату');
const days = computed(() => {
    const offset = (new Date(year.value, month.value, 1).getDay() + 6) % 7;
    const count = new Date(year.value, month.value + 1, 0).getDate();
    return Array.from({ length: Math.ceil((offset + count) / 7) * 7 }, (_, i) => {
        const date = new Date(year.value, month.value, i - offset + 1, 12);
        return { key: dateKey(date.getFullYear(), date.getMonth(), date.getDate()), day: date.getDate(), current: date.getMonth() === month.value };
    });
});
function shift(delta) {
    const date = new Date(year.value, month.value + delta, 1);
    year.value = date.getFullYear();
    month.value = date.getMonth();
}
function open() {
    if (props.disabled) return;
    const date = localDate(props.modelValue);
    year.value = date.getFullYear(); month.value = date.getMonth();
    dialog.value?.showModal();
}
function close() { dialog.value?.close(); }
function showNative(event) {
    try { event.currentTarget.showPicker?.(); } catch { /* Native tap remains available. */ }
}
function choose(value) {
    if (props.maxDate && value > props.maxDate) return;
    emit('update:modelValue', value);
    emit('change');
    close();
}
function today() { const date = new Date(); choose(dateKey(date.getFullYear(),date.getMonth(),date.getDate())); }
function restore() { void nextTick(() => trigger.value?.focus({preventScroll:true})); }
</script>

<template>
    <label v-if="nativePicker" class="relative flex min-h-[72px] min-w-0 flex-col justify-center gap-1 rounded-[16px] px-3 py-3" :class="error ? 'focus-date-invalid' : ''">
        <span class="text-[12px] leading-5 text-[#777]">{{ label }}</span>
        <span class="flex items-center justify-between gap-1 text-[15px] font-medium tabular-nums" :class="error ? 'text-[#C53B32]' : ''">
            {{ display }}
            <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="#999" stroke-width="2" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
        </span>
        <input :id="id" type="date" :value="modelValue" :max="maxDate || undefined" :disabled="disabled"
            :aria-label="label" :aria-invalid="Boolean(error)" :data-focus-setup-error="error ? '' : undefined"
            class="absolute inset-0 h-full w-full cursor-pointer opacity-0" @click="showNative" @change="choose($event.target.value)">
    </label>
    <div v-else class="min-w-0">
        <button :id="id" ref="trigger" type="button" :disabled="disabled" :aria-invalid="Boolean(error)" :data-focus-setup-error="error ? '' : undefined" :aria-label="'Дата ' + (label === 'Уборка' ? 'уборки' : 'проверки')" aria-haspopup="dialog"
            class="focus-date-trigger flex min-h-[72px] w-full min-w-0 flex-col items-start justify-center gap-1 rounded-[16px] px-3 py-3 text-left disabled:opacity-50" :class="error ? 'focus-date-invalid' : ''" @click="open">
            <span class="text-[12px] leading-5" :class="error ? 'text-[#C53B32]' : 'text-[#777]'">{{ error ? (modelValue ? (maxDate ? 'Проверьте дату' : 'Раньше уборки') : 'Укажите дату') : label }}</span>
            <span class="flex w-full min-w-0 items-center justify-between gap-1">
                <span class="text-[15px] font-medium tabular-nums" :class="error ? 'text-[#C53B32]' : modelValue ? 'text-[#2A1F1A]' : 'text-[#777]'">{{ display }}</span>
                <svg class="size-5 shrink-0" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="2.5" y="5" width="19" height="16" rx="2.5" fill="#B5B5B5"/><path d="M2.5 8a3 3 0 0 1 3-3h13a3 3 0 0 1 3 3v2h-19V8Z" fill="#222"/><path d="M7 3v3m10-3v3" stroke="#222" stroke-width="2" stroke-linecap="round"/></svg>
            </span>
        </button>
        <Teleport to="body">
            <dialog ref="dialog" :aria-label="'Дата: ' + label" class="focus-calendar fixed inset-x-0 bottom-0 top-auto m-0 mx-auto w-full max-w-[768px] max-h-[90dvh] overflow-y-auto rounded-t-[24px] border-0 bg-white px-5 pt-4 pb-[max(20px,env(safe-area-inset-bottom))] text-[#2A1F1A] backdrop:bg-black/30" @click.self="close" @close="restore">
                <div class="mb-5 flex items-center justify-between">
                    <h2 class="calendar-title">{{ label }}</h2>
                    <button type="button" autofocus aria-label="Закрыть" class="grid h-[50px] w-[56px] place-items-center rounded-full bg-[#F5F5F5]" @click="close"><svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
                </div>
                <div class="mb-3 flex items-center justify-between">
                    <button type="button" aria-label="Предыдущий месяц" class="grid size-10 place-items-center rounded-full bg-[#F5F5F5]" @click="shift(-1)"><svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m15 6-6 6 6 6"/></svg></button>
                    <span class="text-[16px] font-semibold capitalize">{{ monthLabel }}</span>
                    <button type="button" aria-label="Следующий месяц" class="grid size-10 place-items-center rounded-full bg-[#F5F5F5]" @click="shift(1)"><svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m9 6 6 6-6 6"/></svg></button>
                </div>
                <div class="mb-2 grid grid-cols-7"><span v-for="day in weekdays" :key="day" class="text-center text-[12px] font-medium text-[#777]">{{ day }}</span></div>
                <div class="grid grid-cols-7 gap-1">
                    <button v-for="day in days" :key="day.key" type="button" :disabled="!day.current || Boolean(maxDate && day.key > maxDate)" :aria-label="day.key" :aria-pressed="day.key === modelValue" class="grid h-[clamp(38px,10vw,44px)] place-items-center rounded-[8px] text-[15px]" :class="day.key === modelValue ? 'bg-[#2A1F1A] text-white font-semibold' : day.current && (!maxDate || day.key <= maxDate) ? 'bg-[#F1F1F1]' : 'bg-[#F1F1F1] opacity-40'" @click="choose(day.key)">{{ day.day }}</button>
                </div>
                <button type="button" class="mt-4 min-h-11 w-full rounded-full bg-[#F5F5F5] text-[15px] font-medium" @click="today">Сегодня</button>
            </dialog>
        </Teleport>
    </div>
</template>
<style scoped>
.focus-calendar { font-family: "Manrope", system-ui, sans-serif; }
.calendar-title { font-size: 20px; font-weight: 600; letter-spacing: -.02em; }
.focus-date-trigger.focus-date-invalid { background: #FFF1F0; box-shadow: inset 0 0 0 2px #C53B32; }
</style>
