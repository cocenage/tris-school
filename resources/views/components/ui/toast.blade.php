{{-- resources/views/components/ui/toast.blade.php --}}
@props([
    'position' => 'top-right',
])

@php
    $positionClasses = match ($position) {
        'bottom-center' => 'bottom-4 left-1/2 -translate-x-1/2',
        'top-center' => 'top-4 left-1/2 -translate-x-1/2',
        default => 'top-4 right-4',
    };
@endphp

<div
    x-data="toastSystem()"
    data-tris-toast
    x-on:toast.window="push($event.detail || {})"
    class="fixed {{ $positionClasses }} z-[9999] w-[calc(100%-30px)] max-w-[430px] pointer-events-none"
>
    <div class="flex flex-col gap-[14px]">
        <template x-for="toast in toasts" :key="toast.id">
            <div
                x-show="toast.visible"
                x-transition:enter="transition ease-out duration-300"
                x-transition:enter-start="opacity-0 -translate-y-2 scale-[0.98]"
                x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                x-transition:leave="transition ease-in duration-200"
                x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                x-transition:leave-end="opacity-0 -translate-y-2 scale-[0.98]"
                data-tris-toast-item :data-toast-type="toast.type" class="pointer-events-auto relative overflow-hidden rounded-[26px] border px-[18px] py-[16px] shadow-[0_18px_45px_rgba(15,23,42,0.12)] backdrop-blur-xl"
                :class="toast.theme.wrapper"
            >
                <div class="flex items-center gap-[16px]">
                    <div class="shrink-0" :class="toast.theme.icon" data-tris-toast-icon>
                        <template x-if="toast.type === 'success'">
                            <x-mobile.dock-icon name="approved" />
                        </template>
                        <template x-if="toast.type === 'warning'">
                            <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path opacity=".3" d="M10.25 3.8a2 2 0 0 1 3.5 0l8 14.2a2 2 0 0 1-1.75 3H4a2 2 0 0 1-1.75-3z"/><path d="M11 8a1 1 0 0 1 2 0v5a1 1 0 1 1-2 0zm1 9a1.2 1.2 0 1 0 0 2.4 1.2 1.2 0 0 0 0-2.4"/></svg>
                        </template>
                        <template x-if="toast.type === 'error'">
                            <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="12" r="10" opacity=".3"/><path d="M8.3 8.3a1 1 0 0 1 1.4 0l2.3 2.3 2.3-2.3a1 1 0 0 1 1.4 1.4L13.4 12l2.3 2.3a1 1 0 0 1-1.4 1.4L12 13.4l-2.3 2.3a1 1 0 0 1-1.4-1.4l2.3-2.3-2.3-2.3a1 1 0 0 1 0-1.4"/></svg>
                        </template>
                        <template x-if="!['success','warning','error'].includes(toast.type)">
                            <x-mobile.profile-data-icon name="bell" class="size-6" />
                        </template>
                    </div>

                    <div class="min-w-0 flex-1" :role="toast.path ? 'link' : null" :tabindex="toast.path ? 0 : null" :class="toast.path ? 'cursor-pointer' : ''" @click="open(toast)" @keydown.enter.prevent="open(toast)">
                        <div data-tris-toast-title class="text-[16px] font-semibold leading-[1.35]" :class="toast.theme.title" x-text="toast.title"></div>

                        <div
                            x-show="toast.message"
                            class="mt-[3px] text-[14px] leading-[1.45]"
                            :class="toast.theme.message"
                            x-text="toast.message"
                        ></div>
                    </div>

                    <button
                        type="button"
                        aria-label="Закрыть уведомление" class="shrink-0 rounded-full p-[4px] transition-all duration-300 active:scale-[0.9]"
                        :class="toast.theme.close"
                        @click="remove(toast.id)"
                    >
                        <x-heroicon-o-x-mark class="h-[30px] w-[30px] stroke-[2.3]" />
                    </button>
                </div>
            </div>
        </template>
    </div>
</div>

<script>
    function toastSystem() {
        return {
            toasts: [],

            themes: {
                success: {
                    wrapper: 'bg-[#E9F8EF]/95 border-[#A8DFC0] shadow-[#A8DFC0]/25',
                    icon: 'text-[#168D4B]',
                    title: 'text-[#168D4B]',
                    message: 'text-[#168D4B]/70',
                    close: 'text-[#168D4B] hover:bg-[#168D4B]/10',
                },
                warning: {
                    wrapper: 'bg-[#FFF4D8]/95 border-[#F0D17A] shadow-[#F0D17A]/25',
                    icon: 'text-[#A98700]',
                    title: 'text-[#A98700]',
                    message: 'text-[#A98700]/70',
                    close: 'text-[#A98700] hover:bg-[#A98700]/10',
                },
                info: {
                    wrapper: 'bg-[#E8F1FF]/95 border-[#9CBFFF] shadow-[#9CBFFF]/25',
                    icon: 'text-[#2D64D8]',
                    title: 'text-[#2D64D8]',
                    message: 'text-[#2D64D8]/70',
                    close: 'text-[#2D64D8] hover:bg-[#2D64D8]/10',
                },
                error: {
                    wrapper: 'bg-[#FDEBE7]/95 border-[#F1A89D] shadow-[#F1A89D]/25',
                    icon: 'text-[#C91616]',
                    title: 'text-[#C91616]',
                    message: 'text-[#C91616]/70',
                    close: 'text-[#C91616] hover:bg-[#C91616]/10',
                },
            },

            push(payload) {
                const id = Date.now() + Math.random()
                const type = payload.type ?? 'info'

                const toast = {
                    id,
                    visible: true,
                    type,
                    title: payload.title ?? 'Уведомление',
                    message: payload.message ?? '',
                    path: typeof payload.path === 'string' && /^\/(?:applications\?request=|profile\/push$)/.test(payload.path) ? payload.path : null,
                    theme: this.themes[type] ?? this.themes.info,
                }

                this.toasts.push(toast)

                setTimeout(() => {
                    this.remove(id)
                }, payload.duration ?? 3500)
            },

            open(toast) {
                if (!toast.path) return;
                this.remove(toast.id);
                window.location.assign(toast.path);
            },

            remove(id) {
                const toast = this.toasts.find(item => item.id === id)
                if (!toast) return

                toast.visible = false

                setTimeout(() => {
                    this.toasts = this.toasts.filter(item => item.id !== id)
                }, 220)
            },
        }
    }
</script>