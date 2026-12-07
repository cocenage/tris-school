@props(['steps' => [], 'mode' => 'modal', 'autoStart' => true, 'eventName' => 'open-guide', 'offer' => false, 'mandatory' => false])

@php
    $guideKey = $attributes->get('guide-key', 'default-guide');
    $guideSeen = false;
    $guideProgress = 0;
    if ($mandatory && auth()->check()) {
        $guideProgress = app(\App\Services\Tasks\AcademyOnboardingTask::class)->guideProgress(auth()->user());
    }

    if (auth()->check()) {
        try {
            $guideSeen = \App\Models\UserFormGuide::query()
                ->where('user_id', auth()->id())
                ->where('form_key', $guideKey)
                ->whereNotNull('seen_at')
                ->exists();
        } catch (\Throwable) {
            // The migration may not have been applied yet; keep the guide usable.
        }
    }
@endphp

@if ($mandatory)
    @php($guideSeen = $guideProgress >= count($steps))
@endif

@if ($mode === 'spotlight' && $mandatory)
    @include('components.ui.academy-guide')
@elseif ($mode === 'spotlight')
    @php
        $entryKey = 'tris.guide.manual.v3.'.(auth()->id() ?? 'guest').'.'.(auth()->user()?->role ?? 'guest');
        $spotlightConfig = [
            'seen' => $guideSeen, 'guideKey' => $guideKey, 'eventName' => $eventName,
            'steps' => array_values($steps), 'mandatory' => $mandatory, 'resumeStep' => $guideProgress,
            'entryKey' => $entryKey, 'autoStart' => $autoStart,
            'academyEndpoint' => route('form-guides.academy'), 'seenEndpoint' => route('form-guides.seen'),
        ];
    @endphp
    <div @if($mandatory) data-tris-academy-guide data-guide-entry-key="{{ $entryKey }}" data-guide-home="{{ route('page-home', [], false) }}" @endif
        x-data="trisSpotlightGuide(@js($spotlightConfig))" @keydown.escape.window="if (open) close(!mandatory)">
        @if($offer)
            <div x-show="!seen && !open" x-cloak class="pointer-events-none fixed inset-x-0 z-[36] flex justify-center px-4" style="bottom:calc(max(40px, env(safe-area-inset-bottom, 0px)) + 60px)">
                <div class="pointer-events-auto flex w-full max-w-[340px] items-center gap-3 rounded-[24px] bg-white px-4 py-3 ring-1 ring-black/5">
                    <div class="min-w-0 flex-1"><p class="text-[15px] font-semibold text-[#2A1F1A]">Знакомство с Академией</p><p class="mt-0.5 text-[12px] leading-4 text-[#777777]">Пять разделов за минуту</p></div>
                    <button type="button" class="tris-action-primary shrink-0" @click="start()">Начать</button>
                    <button type="button" class="grid size-8 shrink-0 place-items-center text-[#777777]" aria-label="Пропустить знакомство" @click="close(true)"><x-heroicon-o-x-mark class="size-5" /></button>
                </div>
            </div>
        @endif
        <template x-for="(pane, index) in panes" :key="index">
            <div x-show="open" class="fixed z-[130] bg-black/30 motion-reduce:transition-none" :class="mandatory ? 'pointer-events-auto' : 'pointer-events-none'" :style="`top:${pane.top}px;left:${pane.left}px;width:${pane.width}px;height:${pane.height}px`"></div>
        </template>
        <div x-show="open" x-cloak class="fixed z-[131] rounded-[20px] ring-2 ring-[#317AB4]" :class="mandatory ? 'pointer-events-auto' : 'pointer-events-none'" :style="highlightStyle"></div>
        <div x-show="open" x-cloak x-ref="popup" :style="popupStyle" class="pointer-events-auto fixed z-[132] max-h-[calc(100dvh-32px)] overflow-y-auto rounded-[24px] bg-white p-4 text-[#2A1F1A] ring-1 ring-black/5" role="dialog" @if($mandatory) aria-modal="true" @endif aria-label="{{ $eventName === 'open-tris-guide' ? 'Знакомство с Академией' : 'Как заполнить заявку' }}">
            <p x-show="steps[current]?.chapter" class="mb-1 text-[11px] font-medium text-[#858585]" x-text="steps[current]?.chapter"></p>
            <div class="mb-2 flex items-start justify-between gap-3">
                <h2 class="text-[16px] font-semibold" x-text="steps[current]?.demo === 'widgets' && !nativeWidgets ? 'Всё готово' : steps[current]?.title"></h2>
                <button type="button" @click="close(!mandatory)" class="text-[14px] text-[#52627A]" aria-label="Закрыть обучение">Закрыть</button>
            </div>
            <p class="text-[14px] leading-[1.5] text-[#555]" x-text="steps[current]?.demo === 'widgets' && !nativeWidgets ? 'Теперь ты знаешь основные возможности Академии. В любой момент можешь вернуться к обучению через Профиль → Данные → Поддержка.' : steps[current]?.text"></p>
            @if($mandatory)
                <div x-show="steps[current]?.demo === 'planner'" class="tris-guide-demo" aria-hidden="true">
                    <div class="tris-guide-demo-planner"><span>06</span><span class="tris-guide-demo-tap"></span><span class="tris-guide-demo-sheet"><x-heroicon-o-chevron-up class="size-4" />Задачи</span></div>
                </div>
                <div x-show="steps[current]?.demo === 'swipe'" class="tris-guide-demo" aria-hidden="true">
                    <div class="tris-guide-demo-swipe"><span class="tris-guide-demo-done"><x-heroicon-o-check class="size-5" />Готово</span><span class="tris-guide-demo-row"><x-heroicon-o-home class="size-5" />Уборка <x-heroicon-o-arrow-right class="ml-auto size-4" /></span></div>
                </div>
                <div x-show="steps[current]?.demo === 'hold' || steps[current]?.demo === 'quick'" class="tris-guide-demo" aria-hidden="true">
                    <div class="tris-guide-demo-hold"><span class="tris-guide-demo-hold-icon"><x-heroicon-o-hand-raised class="size-5" /><i></i></span><span>Удерживай → выбери → отпусти</span></div>
                </div>
                <div x-show="steps[current]?.demo === 'quick'" class="tris-guide-quick-preview">
                    <div class="tris-guide-quick-tabs" role="group" aria-label="Примеры быстрых действий">
                        <template x-for="(group,index) in quickItems" :key="group.title"><button type="button" @click="quickIndex = index" :aria-pressed="quickIndex === index" x-text="group.title"></button></template>
                    </div>
                    <div class="tris-guide-quick-example" aria-label="Демонстрация меню, действия не выполняются">
                        <template x-for="(item,index) in (quickItems[quickIndex]?.items || [])" :key="index"><div><span x-text="item"></span><x-heroicon-o-chevron-right class="size-3 shrink-0 text-[#999]" /></div></template>
                    </div>
                    <p class="mt-1 text-[11px] text-[#777]">Выбирай кнопки для просмотра примеров. Рабочие действия не выполняются.</p>
                </div>
                <div x-show="steps[current]?.demo === 'search'" class="tris-guide-demo" aria-label="Пример поиска">
                    <div class="tris-guide-search-example"><x-heroicon-o-magnifying-glass class="size-4" /><span>инвентарь</span></div>
                    <div class="tris-guide-search-categories"><span>Все</span><span>Инструкции</span><span>Заявки</span><span>Разделы</span></div>
                    <p class="mt-2 text-[11px] text-[#777]">Пример категорий результатов, не реальные записи.</p>
                </div>
                <div x-show="steps[current]?.demo === 'widgets' && nativeWidgets" class="tris-guide-widget-grid">
                    <div><div class="tris-guide-widget-preview"><strong>07</strong><small>Добрый день!</small></div><span>Фокус</span></div>
                    <div><div class="tris-guide-widget-preview tris-guide-widget-planner"><i></i><i></i><i></i></div><span>Планер</span></div>
                    <div><div class="tris-guide-widget-preview"><strong>07</strong><small>Добрый день!</small><div class="tris-guide-widget-planner"><i></i><i></i></div></div><span>Фокус + Планер</span></div>
                </div>
            @endif
            <p x-show="saveError" x-text="saveError" class="mt-2 text-[13px] text-[#C53B32]" role="alert"></p>
            <div class="mt-4 flex items-center justify-between gap-3">
                <span class="text-[12px] text-[#7D8CA3]" x-text="(current + 1) + ' / ' + steps.length"></span>
                <div class="flex gap-2">
                    <button type="button" x-show="current > 0" @click="back()" class="rounded-full bg-[#F1F4F8] px-4 py-2 text-[14px]">Назад</button>
                    <button type="button" @click="next()" :disabled="moving || saving || (mandatory && !ready)" class="{{ $eventName === 'open-tris-guide' ? 'tris-action-primary' : 'rounded-full bg-[#213259] px-4 py-2 text-[14px] text-white' }}" x-text="current === steps.length - 1 ? 'Готово' : 'Далее'"></button>
                </div>
            </div>
        </div>
    </div>
@else
<div
    x-data="{
        open: false,
        seen: @js($guideSeen),
        guideKey: @js($guideKey),
        markSeen() {
            if (this.seen) return;

            this.seen = true;
            fetch(@js(route('form-guides.seen')), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
                },
                body: JSON.stringify({ guide_key: this.guideKey }),
            }).catch(() => {});
        },
        init() {
            if (!this.seen) {
                setTimeout(() => { this.open = true; }, 350);
            }

            window.addEventListener('open-guide', () => {
                this.open = true;
            });

            window.addEventListener('close-guide', (event) => {
                this.close(event.detail?.save ?? true);
            });

            this.$watch('open', value => {
                document.documentElement.classList.toggle('overflow-hidden', value);
                document.body.classList.toggle('overflow-hidden', value);
            });
        },
        close(save = true) {
            this.open = false;

            if (save) {
                this.markSeen();
            }
        }
    }"
>
    <div
        x-show="open"
        x-cloak
        class="fixed inset-0 z-[130]"
        @keydown.escape.window="close(true)"
        style="display: none;"
    >
        <div
            class="absolute inset-0 bg-black/45 backdrop-blur-[6px]"
            x-show="open"
            x-transition:enter="transition duration-300 ease-out"
            x-transition:enter-start="opacity-0"
            x-transition:enter-end="opacity-100"
            x-transition:leave="transition duration-200 ease-in"
            x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0"
            @click="close(true)"
        ></div>

        <div class="absolute inset-0 overflow-y-auto">
            <div class="flex min-h-full items-center justify-center px-[15px] py-6">
                <div
                    x-show="open"
                    x-transition:enter="transition duration-300 ease-out"
                    x-transition:enter-start="opacity-0 translate-y-4 scale-[0.97]"
                    x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                    x-transition:leave="transition duration-200 ease-in"
                    x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                    x-transition:leave-end="opacity-0 translate-y-2 scale-[0.985]"
                    @click.stop
                    class="relative w-full max-w-[768px] overflow-hidden rounded-[28px] bg-white shadow-[0_20px_60px_rgba(0,0,0,0.22)]"
                >
                    @if (count($steps) > 0)
                        <div
                            x-data="{ current: 0, steps: @js(array_values($steps)) }"
                            class="flex min-h-[80vh] flex-col bg-white"
                        >
                            <div class="flex items-center justify-between px-[20px] pt-[20px]">
                                <div class="flex gap-[6px]">
                                    <template x-for="(_, index) in steps" :key="index">
                                        <div
                                            class="h-[5px] rounded-full transition-all duration-300"
                                            :class="index <= current ? 'w-[26px] bg-[#111111]' : 'w-[5px] bg-[#DADADA]'"
                                        ></div>
                                    </template>
                                </div>

                                <button
                                    type="button"
                                    @click="close(true)"
                                    class="flex h-[42px] w-[42px] items-center justify-center rounded-full bg-[#F4F4F4] text-[#111111]"
                                    aria-label="Закрыть инструкцию"
                                >
                                    <x-heroicon-o-x-mark class="h-[20px] w-[20px] stroke-[2.4]" />
                                </button>
                            </div>

                            <div class="flex flex-1 flex-col px-[20px] pb-[20px] pt-[18px]">
                                <template x-for="(step, index) in steps" :key="index">
                                    <div x-show="current === index" class="flex flex-1 flex-col">
                                        <template x-if="step.image">
                                            <div class="mb-[18px] flex h-[220px] items-center justify-center overflow-hidden rounded-[24px] bg-[#F4F7FB]">
                                                <img :src="step.image" :alt="step.title" class="h-full w-full object-contain">
                                            </div>
                                        </template>

                                        <h2 class="text-[22px] font-semibold tracking-[-0.02em] text-[#111111]" x-text="step.title"></h2>
                                        <p class="pt-[12px] text-[16px] leading-[1.5] text-black/55" x-text="step.text"></p>

                                        <div class="mt-auto flex gap-[10px] pt-[28px]">
                                            <x-ui.button
                                                variant="secondary"
                                                type="button"
                                                x-show="current > 0"
                                                @click="current--"
                                            >
                                                Назад
                                            </x-ui.button>
                                            <x-ui.button
                                                variant="primary"
                                                type="button"
                                                @click="current < steps.length - 1 ? current++ : close(true)"
                                            >
                                                <span x-text="current < steps.length - 1 ? 'Продолжить' : 'Понятно'"></span>
                                            </x-ui.button>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    @else
                        {{ $slot }}
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>
@endif
