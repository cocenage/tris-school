@php
    $config = ['steps' => array_values($steps), 'progress' => $guideProgress, 'endpoint' => route('form-guides.academy', [], false), 'home' => route('page-home', [], false), 'release' => route('page-menu', [], false).'#academy-release'];
    $entryKey = 'tris.guide.manual.v3.'.auth()->id().'.'.auth()->user()?->role;
@endphp
<aside data-tris-academy-guide data-guide-config="{{ json_encode($config, JSON_INVALID_UTF8_SUBSTITUTE) }}"
    data-guide-entry-key="{{ $entryKey }}" data-guide-home="{{ $config['home'] }}"
    class="tris-live-tour" aria-label="Знакомство с Академией" hidden>
    <div data-guide-card class="tris-live-tour-card" role="region" aria-label="Текущий шаг обучения">
        <div class="tris-live-tour-meta">
            <span data-guide-chapter>TRIS Academy</span><span data-guide-progress></span>
            <button type="button" data-guide-close aria-label="Закрыть обучение"><x-heroicon-o-x-mark class="size-5" /></button>
        </div>
        <div class="tris-live-tour-track" aria-hidden="true"><i data-guide-track></i></div>
        <div data-guide-copy aria-live="polite">
            <h2 data-guide-title></h2>
            <p data-guide-text></p>
        </div>
        <p data-guide-error class="tris-guide-error" role="status" hidden></p>
        <div class="tris-live-tour-actions">
            <button type="button" data-guide-back>Назад</button>
            <button type="button" data-guide-next>Далее <x-heroicon-o-chevron-right class="size-4" /></button>
        </div>
        <button type="button" data-guide-article hidden>Читать статью о релизе <x-heroicon-o-arrow-up-right class="size-4" /></button>
    </div>
</aside>
