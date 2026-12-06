@component('layouts.app', ['title' => 'Обучение · TRIS Academy'])
    <section class="tris-request-form mx-auto min-h-full max-w-3xl bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#2A1F1A]">
        <x-mobile.page-header title="Обучение" class="mb-5" />
        <div class="space-y-4 rounded-[24px] bg-white p-4">
            <h2 class="text-[20px] font-semibold tracking-[-0.025em]">Знакомство с Академией</h2>
            <p class="text-[14px] leading-5 text-[#777]">Пройди уроки курса. Прогресс сохраняется, а задача в Планере исчезнет автоматически после завершения.</p>
            @include('learning.progress')
            @if ($progress['resume'])
                <a href="{{ route('learning.lesson', ['course' => \App\Services\Learning\LearningCatalog::COURSE_SLUG, 'lesson' => $progress['resume']->slug]) }}" class="tris-action-primary flex min-h-12 w-full items-center justify-center rounded-full bg-[#DDEAF8] px-5 py-3 text-[14px] font-semibold text-[#183C61]">{{ $progress['completed'] ? 'Продолжить обучение' : 'Начать обучение' }}</a>
            @elseif($progress['total'])
                <a href="{{ route('page-home') }}" class="tris-action-primary flex min-h-12 w-full items-center justify-center rounded-full bg-[#DDEAF8] px-5 py-3 text-[14px] font-semibold text-[#183C61]">Вернуться в Фокус</a>
            @endif
        </div>
        <h2 class="mt-6 mb-2 text-[18px] font-semibold tracking-[-0.025em]">Уроки</h2>
        <ol class="rounded-[24px] bg-white px-4">
            @forelse ($lessons as $lesson)
                @php($done = (bool) $progress['records']->get($lesson->id)?->completed_at)
                <li class="border-b border-dashed border-[#E4E4E4] last:border-0">
                    <a href="{{ route('learning.lesson', ['course' => \App\Services\Learning\LearningCatalog::COURSE_SLUG, 'lesson' => $lesson->slug]) }}" class="flex min-h-[64px] items-center gap-3 py-3">
                        <span class="grid size-8 shrink-0 place-items-center rounded-full text-[13px] font-semibold tabular-nums {{ $done ? 'bg-[#E8F4EA] text-[#417850]' : 'bg-[#F5F5F5] text-[#777]' }}">
                            @if($done)<x-heroicon-o-check class="size-4" />@else{{ $loop->iteration }}@endif
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block text-[15px] font-medium">{{ $lesson->title }}</span>
                            <span class="mt-1 block text-[13px] leading-5 text-[#777]">{{ $done ? 'Пройдено' : ($lesson->short_description ?: 'Открыть урок') }}</span>
                        </span>
                        <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999]" />
                    </a>
                </li>
            @empty
                <li class="py-4 text-[14px] text-[#777]">Учебные материалы пока не опубликованы.</li>
            @endforelse
        </ol>
        <x-mobile.page-action-bar :back="route('page-home')" />
    </section>
@endcomponent
