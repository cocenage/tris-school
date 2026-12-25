@php
    $trisAuthScreen = request()->routeIs('landing.page') || (app()->environment('mobiledev') && request()->routeIs('access.pending', 'access.rejected'));
    $trisWelcomeScreen = request()->routeIs('landing.page') && ! auth()->check();
    $trisMobileShell = \App\Services\MobilePreview::usesShell(request());
    $trisImmersive = request()->routeIs('page-home.instructions.single', 'page-checks.control*', 'page-apartments', 'page-apartments.show');
    $trisBottomFade = match (true) {
        request()->routeIs('page-apartments.show', 'page-shift-plan') => 'instruction',
        request()->routeIs('page-tasks') && request()->boolean('create') => 'requests',
        request()->routeIs('page-applications', 'page-applications.*', 'page-apartments', 'page-users', 'page-users.show', 'page-profile', 'page-quality-department', 'mobile.push', 'profile.devices', 'profile.devices.decision') => 'requests',
        request()->routeIs('page-home.instructions.single') => 'instruction',
        request()->routeIs('page-home.instructions', 'page-home.instructions.category') => 'knowledge',
        request()->routeIs('page-menu') => 'menu',
        request()->routeIs('page-checks') => 'checks',
        request()->routeIs('tea.*', 'page-profile.checks.result', 'page-coachings.show', 'antigoccia.show', 'page-coachings.create', 'antigoccia.index') => 'requests',
        request()->routeIs('page-profile.checks', 'page-profile.all-checks') => 'check-history',
        default => null,
    };
    $rolePreview = app(\App\Services\RolePreviewContext::class);
    $previewRoleLabel = match ($rolePreview->displayRole()) {
        'supervisor' => 'Супервайзер',
        'cleaner' => 'Клинер',
        default => null,
    };
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @include('partials.academy-web-version')

    <title>{{ $title ?? config('app.name') }}</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
    @if($trisWelcomeScreen)
        <link rel="stylesheet" href="{{ asset('css/tris-auth-welcome.css').'?v='.filemtime(public_path('css/tris-auth-welcome.css')) }}">
    @endif
    @if($trisMobileShell)
        <link rel="stylesheet" href="{{ asset('css/tris-app-shell.css').'?v='.filemtime(public_path('css/tris-app-shell.css')) }}">
        @if(app()->environment('mobiledev'))
            <link rel="stylesheet" href="{{ asset('css/tris-atmosphere.css').'?v='.filemtime(public_path('css/tris-atmosphere.css')) }}">
        @endif
    @endif
    <x-ui.page-link-runtime />
    @unless($previewRoleLabel)
        @include('mobile.push-bridge')
    @endunless

</head>

<body class="{{ request()->routeIs('page-home.instructions.single') ? 'bg-white' : 'bg-[#FAFAFA]' }} text-[#111]">
    @if(app()->environment('mobiledev') && auth()->user()?->isApproved() && !$previewRoleLabel)
        <span hidden data-tris-widget-session data-tris-widget-role="{{ auth()->user()->role }}"></span>
    @endif
    @if($trisWelcomeScreen)
        <main class="tris-auth-viewport">{{ $slot }}</main>
    @else

    <div class="mx-auto flex h-[100dvh] w-full max-w-[768px] flex-col overflow-hidden bg-[#FAFAFA] {{ $trisMobileShell ? 'tris-app-shell' : '' }}" @if($trisMobileShell) data-dock-autohide="{{ $trisImmersive && !$previewRoleLabel ? 'true' : 'false' }}" @if($previewRoleLabel) data-role-preview @endif @if($trisBottomFade) data-bottom-fade="{{ $trisBottomFade }}" @endif @endif>

        <header class="relative shrink-0">
            @if(auth()->user()?->isApproved() && ! $trisMobileShell)
                <div class="flex justify-end px-4"><x-ui.copy-page-link :compact="true" /></div>
            @endif
            @unless(request()->routeIs('profile.devices', 'profile.devices.decision'))
            @includeIf('components.partials.⚡header', [
                'header' => $header ?? null,
            ])
            @endunless
        </header>

        <main class="min-h-0 flex-1 overflow-y-auto rounded-[50px] bg-white">
            {{ $slot }}
                </main>

   @auth
    @unless($trisAuthScreen)
        <livewire:access.required />
    @endunless
@endauth

        <x-ui.toast />

        @if($trisMobileShell && request()->routeIs('page-applications.*') && !request()->routeIs('page-applications.inventory', 'page-applications.salary', 'page-applications.schedule', 'page-applications.feedback', 'page-applications.vacation', 'page-applications.weekend'))
            <x-mobile.page-action-bar :back="route('page-applications')" />
        @elseif($trisMobileShell && request()->routeIs('page-home.instructions.category'))
            <x-mobile.page-action-bar :back="route('page-home.instructions')" class="tris-knowledge-actions" />
        @elseif($trisMobileShell && request()->routeIs('page-home.instructions.single'))
            @php
                $articleParam = request()->route('instruction');
                $dockInstruction = $articleParam instanceof \App\Models\Instruction
                    ? $articleParam
                    : \App\Models\Instruction::query()->where('slug', $articleParam)->first();
                $dockCategory = $dockInstruction?->instruction_category_id ? $dockInstruction->category : null;
                $dockRoot = $dockCategory?->parent_id ? $dockCategory->parent : $dockCategory;
                $articleBack = $dockRoot ? route('page-home.instructions.category', $dockRoot->slug) : route('page-home.instructions');
            @endphp
            <x-mobile.page-action-bar :back="$articleBack" class="tris-article-actions">
                <button type="button" class="tris-action-back" data-article-contents-button aria-label="Содержание" title="Содержание"
                    data-sheet-open="tris-sheet-articleContents" aria-controls="tris-sheet-articleContents" aria-expanded="false" aria-haspopup="dialog">
                    <x-heroicon-o-list-bullet class="size-5" />
                </button>
                <button type="button" class="tris-action-back" data-sheet-open="tris-sheet-articleSearch" aria-controls="tris-sheet-articleSearch" aria-expanded="false" aria-haspopup="dialog" aria-label="Поиск по статье" title="Поиск по статье">
                    <x-heroicon-o-magnifying-glass class="size-5" />
                </button>
            </x-mobile.page-action-bar>
        @elseif($trisMobileShell && request()->routeIs('page-users.show', 'page-profile') && auth()->user()?->canViewAllStaffActivity() && ($returnApartment = \App\Services\Apartments\ApartmentReturn::resolve(request()->query('fromApartment'))))
            <x-mobile.page-action-bar :back="route('page-apartments.show', ['apartment' => $returnApartment, 'view' => 'staff'])" class="tris-article-actions" />
        @elseif($trisMobileShell && request()->routeIs('page-apartments.show'))
            @php
                $apartmentBack = request()->has('section') || in_array(request()->query('view'), ['files', 'staff', 'journal'], true)
                    ? route('page-apartments.show', ['apartment' => request()->route('apartment')] + (is_string(request()->query('q')) && filled(request()->query('q')) ? ['q' => \Illuminate\Support\Str::limit(request()->query('q'), 160, '')] : []))
                    : route('page-apartments');
            @endphp
            <x-mobile.page-action-bar :back="$apartmentBack" class="tris-article-actions" />
        @endif
        @if($trisMobileShell && $trisBottomFade)
            <div class="tris-bottom-fade" aria-hidden="true"></div>
        @endif
        @if($previewRoleLabel)
            <form id="tris-role-preview-exit-form" method="POST" action="{{ route('role-preview.clear') }}" hidden>@csrf</form>
            @if($trisMobileShell)
                <div class="tris-preview-fallback" data-tris-preview-fallback>
                    <x-mobile.page-action-bar />
                </div>
            @else
                <div class="flex justify-end px-4 py-2"><x-mobile.preview-exit :label="$previewRoleLabel" /></div>
            @endif
        @endif
        @unless($trisAuthScreen)
        <footer class="shrink-0">
            @if($trisMobileShell)
                <x-mobile.dock />

            @else
                @includeIf('components.partials.⚡navbar')
            @endif
        </footer>
        @if($trisMobileShell)
                @if(in_array(auth()->user()?->role, ['cleaner', 'supervisor', 'admin'], true) && !$rolePreview->isActive() && request()->routeIs('page-home', 'page-profile', 'page-menu', 'page-applications', 'page-checks', 'page-home.instructions', 'page-apartments'))
                    <x-ui.guide mode="spotlight" guide-key="tris-academy-intro-v3" event-name="open-tris-guide" :mandatory="true" :auto-start="false" :offer="false" :steps="[
                        ['id' => 'focus', 'chapter' => 'Фокус', 'url' => route('page-home', [], false), 'target' => 'academy-focus-content', 'fallback' => 'academy-focus', 'title' => 'Твой рабочий день', 'text' => 'Пульс собирает всё важное на сегодня. Выделенные слова открывают подробности. Трис всегда возвращает в Фокус.'],
                        ['id' => 'planner', 'chapter' => 'Фокус', 'url' => route('page-home', [], false), 'target' => 'academy-planner', 'fallback' => 'academy-focus', 'title' => 'Планер', 'text' => 'Большая дата открывает Планер. Можно также потянуть панель задач вверх.'],
                        ['id' => 'tasks', 'chapter' => 'Фокус', 'url' => route('page-home', [], false), 'target' => 'academy-tasks', 'fallback' => 'academy-focus', 'title' => 'Задачи и календарь', 'text' => 'Свайп вправо завершает обычную задачу, влево открывает привязанный чат. Во вкладке Календарь — рабочий график.'],
                        ['id' => 'quick-actions', 'chapter' => 'Фокус', 'url' => route('page-home', [], false), 'target' => 'academy-focus', 'title' => 'Быстрые действия', 'text' => 'Это настоящее меню быстрых действий. Удерживай любую из пяти кнопок навбара, чтобы открыть её меню.'],
                        ['id' => 'requests', 'chapter' => 'Разделы', 'url' => route('page-applications', [], false), 'target' => 'academy-requests', 'title' => 'Заявки', 'text' => 'Инвентарь, зарплата, выходной, отпуск, график и обратная связь. Здесь видны статус и ответы.'],
                        ['id' => 'checks', 'chapter' => 'Разделы', 'url' => route('page-checks', [], false), 'target' => 'academy-checks', 'title' => 'Контроли', 'text' => auth()->user()->canViewAllStaffActivity() ? 'Проверки, коучинги и Антикапля.' : 'Твои проверки и рекомендации.'],
                        ['id' => 'knowledge', 'chapter' => 'Разделы', 'url' => route('page-home.instructions', [], false), 'target' => 'academy-base', 'title' => 'База знаний', 'text' => 'Рабочие инструкции и профессиональное обучение. Открой категорию, чтобы найти материал.'],
                        ['id' => 'search', 'chapter' => 'Разделы', 'url' => route('page-menu', [], false), 'target' => 'academy-search-field', 'fallback' => 'academy-search', 'title' => 'Глобальный поиск', 'text' => 'Ищи квартиры, инструкции, заявки, файлы и доступных сотрудников. Категории помогают сузить результаты.'],
                        ['id' => 'apartments', 'chapter' => 'Разделы', 'url' => route('page-apartments', [], false), 'target' => 'academy-apartments-page', 'fallback' => 'academy-search', 'title' => 'Квартиры', 'text' => 'Карточки квартир, сведения и доступные файлы.'],
                        ['id' => 'menu', 'chapter' => 'Разделы', 'url' => route('page-menu', [], false), 'target' => 'academy-menu-cards', 'fallback' => 'academy-search', 'title' => 'Меню', 'text' => 'Справочники, новости и уведомления.'],
                        ['id' => 'profile', 'chapter' => 'Разделы', 'url' => route('page-profile', [], false), 'target' => 'academy-profile-page', 'fallback' => 'academy-focus', 'title' => 'Профиль', 'text' => 'Твои данные, качество, развитие и настройки. Из Фокуса профиль открывается нажатием на своё имя.'],
                        ['id' => 'widgets', 'chapter' => 'Готово', 'url' => route('page-home', [], false), 'target' => 'academy-focus', 'title' => 'Виджеты', 'text' => 'Удерживай рабочий стол Android → Виджеты → TRIS Academy. Добавь Фокус, Планер или Фокус + Планер и настрой высоту. Подробнее — в статье.'],
                    ]" />
                    @include('components.ui.academy-page-hint')
                @endif
        @endif
        @endunless
        </div>
    @endif

<script src="https://telegram.org/js/telegram-web-app.js"></script>
    @livewireScripts
    <script>
    (() => {
        if (window.__trisScreenPermission) return;
        window.__trisScreenPermission = true;
        const invoke = method => {
            const cap = window.Capacitor;
            if (cap?.getPlatform?.() !== 'android' || !cap.nativePromise) return;
            Promise.resolve(cap.nativePromise('TrisWidgets', method, {})).catch(() => {});
        };
        const refresh = () => invoke('refreshScreenshotPermission');
        document.addEventListener('livewire:navigating', () => invoke('revokeScreenshotPermission'));
        document.addEventListener('livewire:navigated', refresh);
        document.addEventListener('submit', e => {
            if (e.target.action?.includes('/logout')) invoke('revokeScreenshotPermission');
        }, true);
        document.addEventListener('click', e => {
            const a = e.target.closest('a,button');
            if (a && (a.closest('form')?.action?.includes('/logout') || a.getAttribute('href')?.includes('/logout'))) invoke('revokeScreenshotPermission');
        }, true);
        window.addEventListener('pagehide', () => invoke('revokeScreenshotPermission'));
        window.addEventListener('pageshow', refresh);
        document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', refresh);
        else refresh();
    })();
    </script>
    @if(app()->environment('mobiledev'))
        <script src="{{ asset('js/tris-dev-widgets.js').'?v='.filemtime(public_path('js/tris-dev-widgets.js')) }}" defer data-navigate-once></script>
        <script src="{{ asset('js/tris-atmosphere.js').'?v='.filemtime(public_path('js/tris-atmosphere.js')) }}" defer data-navigate-once></script>
    @endif
    @if($trisMobileShell)
        <script src="{{ asset('js/tris-app-shell.js').'?v='.filemtime(public_path('js/tris-app-shell.js')) }}" defer data-navigate-once></script>
        <script src="{{ asset('js/tris-academy-guide.js').'?v='.filemtime(public_path('js/tris-academy-guide.js')) }}" defer data-navigate-once></script>
    @endif

    @if(auth()->user()?->isApproved() && $rolePreview->displayRole() === null)
        <span hidden data-tris-device-probe="{{ route('profile.devices.pending', [], false) }}" data-device-page="{{ route('profile.devices', [], false) }}"></span>
        <script src="{{ asset('js/tris-device-link.js').'?v='.filemtime(public_path('js/tris-device-link.js')) }}" defer data-navigate-once></script>
    @endif
</body>
</html>
