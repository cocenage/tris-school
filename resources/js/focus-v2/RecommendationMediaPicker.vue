<script setup>
import { computed, ref, onBeforeUnmount } from 'vue';

const props = defineProps({
    disabled: Boolean,
    count: { type: Number, default: 0 },
    limit: { type: Number, default: 10 },
});
const emit = defineEmits(['select']);
const picker = ref(null);
const nativeInput = ref(null);
const mediaTypes = 'image/jpeg,image/png,image/webp,image/heic,image/heif,video/mp4,video/quicktime,video/webm';
const nativeAccept = computed(() => 'application/x-tris-gallery-' + Math.max(1, props.limit - props.count) + ',' + mediaTypes);
function open(){
    if (props.disabled || props.count >= props.limit) return;
    const bridge = window.Capacitor;
    if (bridge?.isPluginAvailable?.('TrisMediaPicker') || (bridge?.isNativePlatform?.() && bridge?.getPlatform?.() === 'android')) {
        nativeInput.value?.click();
        return;
    }
    const focused = document.activeElement;
    if (focused?.matches('textarea, input:not([type=file])')) focused.blur();
    if (!picker.value?.open) picker.value?.showModal();
}
function select(event){
    picker.value?.close();
    emit('select', event);
}
onBeforeUnmount(() => picker.value?.close());
</script>

<template>
    <div class="shrink-0">
        <button type="button" class="grid size-11 place-items-center rounded-full bg-transparent text-[#2A1F1A] disabled:opacity-40"
            :disabled="disabled || count>=limit" aria-label="Добавить фото и видео" title="Добавить фото и видео" @click="open">
            <svg class="size-6" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <rect x="2.5" y="3.5" width="19" height="17" rx="4" fill="#B5B5B5"/>
                <circle cx="15.7" cy="8.5" r="2" fill="#222"/>
                <path d="m3.7 16 4.7-5a1.8 1.8 0 0 1 2.6 0l3.6 3.8 1.7-1.6a1.7 1.7 0 0 1 2.3 0l1.7 1.7v2.6a2.8 2.8 0 0 1-2.8 2.8H6.5a2.8 2.8 0 0 1-2.8-2.8V16Z" fill="#222"/>
            </svg>
        </button>
        <input ref="nativeInput" type="file" multiple :accept="nativeAccept" class="sr-only" :disabled="disabled || count>=limit" @change="select">
        <Teleport to="body">
            <dialog ref="picker" class="recommendation-media-picker" aria-label="Добавить фото или видео" @click.self="picker?.close()">
                <div class="rounded-t-[24px] bg-white px-5 pt-3 pb-[max(20px,env(safe-area-inset-bottom))]">
                    <div class="mx-auto mb-3 h-1 w-9 rounded-full bg-[#DADADA]" aria-hidden="true"></div>
                    <div class="mb-2 flex items-center justify-between gap-3">
                        <h4 class="text-[20px] font-semibold tracking-tight text-[#2A1F1A]">Фото и видео <span class="ml-1 text-[13px] font-medium text-[#777]">{{ count }}/{{ limit }}</span></h4>
                        <button type="button" class="grid size-10 shrink-0 place-items-center bg-transparent text-[#2A1F1A]" aria-label="Закрыть выбор медиа" @click="picker?.close()">
                            <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
                        </button>
                    </div>
                    <div class="divide-y divide-[#EEEEEE]">
                        <label class="relative flex min-h-[56px] cursor-pointer items-center gap-3 py-3 text-[15px] font-medium text-[#2A1F1A]">
                            <svg class="size-6 shrink-0" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3 8a3 3 0 0 1 3-3h2l1.5-2h5L16 5h2a3 3 0 0 1 3 3v10a3 3 0 0 1-3 3H6a3 3 0 0 1-3-3z" fill="#B5B5B5"/><circle cx="12" cy="13" r="4" fill="#222"/></svg>
                            Сделать фото
                            <input type="file" accept="image/jpeg,image/png,image/webp,image/heic,image/heif" capture="environment" aria-label="Сделать фото" class="absolute inset-0 size-full cursor-pointer opacity-0" @change="select">
                        </label>
                        <label class="relative flex min-h-[56px] cursor-pointer items-center gap-3 py-3 text-[15px] font-medium text-[#2A1F1A]">
                            <svg class="size-6 shrink-0" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="2.5" y="5" width="13.5" height="14" rx="3" fill="#B5B5B5"/><path d="m16 10 5-3v10l-5-3z" fill="#222"/></svg>
                            Снять видео
                            <input type="file" accept="video/mp4,video/quicktime,video/webm" capture="environment" aria-label="Снять видео" class="absolute inset-0 size-full cursor-pointer opacity-0" @change="select">
                        </label>
                        <label class="relative flex min-h-[56px] cursor-pointer items-center gap-3 py-3 text-[15px] font-medium text-[#2A1F1A]">
                            <svg class="size-6 shrink-0" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="2.5" y="3.5" width="19" height="17" rx="4" fill="#B5B5B5"/><circle cx="15.7" cy="8.5" r="2" fill="#222"/><path d="m3.7 16 4.7-5a1.8 1.8 0 0 1 2.6 0l3.6 3.8 1.7-1.6a1.7 1.7 0 0 1 2.3 0l1.7 1.7v2.6a2.8 2.8 0 0 1-2.8 2.8H6.5a2.8 2.8 0 0 1-2.8-2.8V16Z" fill="#222"/></svg>
                            Выбрать из галереи
                            <input type="file" multiple :accept="mediaTypes" aria-label="Выбрать из галереи" class="absolute inset-0 size-full cursor-pointer opacity-0" @change="select">
                        </label>
                    </div>
                </div>
            </dialog>
        </Teleport>
    </div>
</template>
<style scoped>
.recommendation-media-picker{position:fixed;inset:auto 0 0;margin:0 auto;width:100%;max-width:768px;max-height:90dvh;overflow:auto;padding:0;border:0;border-radius:24px 24px 0 0;color:#2A1F1A;background:white}
.recommendation-media-picker::backdrop{background:rgba(0,0,0,.3)}
</style>
