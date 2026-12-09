@php
    $trisAuthScreen = app()->environment('mobiledev') && request()->routeIs('landing.page', 'access.pending', 'access.rejected');
    $trisWelcomeScreen = $trisAuthScreen && request()->routeIs('landing.page') && ! auth()->check();
    $trisMobileShell = (app()->environment('mobiledev') || \App\Services\MobilePreview::active(request())) && auth()->user()?->isApproved();
    $trisImmersive = request()->routeIs('page-home.instructions.single', 'page-checks.control*', 'page-apartments', 'page-apartments.show');
    $trisBottomFade = match (true) {
        request()->routeIs('page-apartments.show', 'page-shift-plan') => 'instruction',
        request()->routeIs('page-tasks') && request()->boolean('create') => 'requests',
        request()->routeIs('page-applications', 'page-applications.*', 'page-apartments', 'page-users', 'page-users.show', 'page-profile', 'page-quality-department', 'mobile.push') => 'requests',
        request()->routeIs('page-home.instructions.single') => 'instruction',
        request()->routeIs('page-home.instructions', 'page-home.instructions.category') => 'knowledge',
        request()->routeIs('page-menu') => 'menu',
        request()->routeIs('page-checks') => 'checks',
        request()->routeIs('page-profile.checks.result', 'page-coachings.show', 'antigoccia.show', 'page-coachings.create', 'antigoccia.index') => 'requests',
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
        <span hidden data-tris-widget-session></span>
    @endif
    @if($trisWelcomeScreen)
        <main class="tris-auth-viewport">{{ $slot }}</main>
    @else

    <div class="mx-auto flex h-[100dvh] w-full max-w-[768px] flex-col overflow-hidden bg-[#FAFAFA] {{ $trisMobileShell ? 'tris-app-shell' : '' }}" @if($trisMobileShell) data-dock-autohide="{{ $trisImmersive && !$previewRoleLabel ? 'true' : 'false' }}" @if($previewRoleLabel) data-role-preview @endif @if($trisBottomFade) data-bottom-fade="{{ $trisBottomFade }}" @endif @endif>

        <header class="relative shrink-0">
            @if(auth()->user()?->isApproved() && ! $trisMobileShell)
                <div class="flex justify-end px-4"><x-ui.copy-page-link :compact="true" /></div>
            @endif
            @includeIf('components.partials.⚡header', [
                'header' => $header ?? null,
            ])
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
                @if(in_array(auth()->user()?->role, ['cleaner', 'supervisor', 'admin'], true) && !$previewRoleLabel && request()->routeIs('page-home', 'page-profile'))
                    <x-ui.guide mode="spotlight" guide-key="tris-academy-intro-v2" event-name="open-tris-guide" :mandatory="true" :auto-start="false" :offer="false" :steps="[
                        ['target' => 'academy-planner', 'title' => 'Открой Планер', 'text' => 'Нажми на большую дату или потяни список задач вверх. Нажми на месяц, чтобы сразу открыть календарь.', 'demo' => 'planner'],
                        ['target' => 'academy-tasks', 'title' => 'Работай с задачами', 'text' => auth()->user()->role === 'admin' ? 'Свайп вправо отмечает обычную задачу выполненной. В календаре команды проверяй состав смены, а в конце списка открывай планирование на завтра.' : 'Свайп вправо отмечает обычную задачу выполненной. Если к уборке привязан чат квартиры, свайп влево открывает его. Вкладка «Календарь» показывает график.', 'demo' => 'swipe'],
                        ['target' => 'academy-search', 'title' => 'Найди квартиру быстрее', 'text' => 'Нажми на лупу и введи название квартиры. Или удерживай лупу, чтобы сразу открыть список квартир. Нет доступа? Открой карточку и нажми «Запросить доступ».', 'demo' => 'hold'],
                        ['target' => 'academy-requests', 'title' => 'Создай заявку за секунды', 'text' => 'Удерживай значок заявок, проведи пальцем до нужного пункта и отпусти. Так можно сразу запросить инвентарь или выходной. Статус и решение появятся в заявках.', 'demo' => 'hold'],
                        ['target' => 'academy-checks', 'title' => 'Проверяй качество', 'text' => in_array(auth()->user()->role, ['supervisor', 'admin'], true) ? 'Удерживай значок контролей, чтобы создать контроль, коучинг или Антикаплю. Синяя отметка незавершённой работы в меню позволяет продолжить контроль.' : 'Открой контроли, чтобы увидеть нарушения, фотографии и рекомендации. Удерживай значок, чтобы сразу перейти к Антикапле.', 'demo' => 'hold'],
                        ['target' => 'academy-base', 'title' => 'Вернись к инструкции', 'text' => 'Удерживай Базу знаний для быстрого перехода к разделам. Если прервал чтение, выбери «Продолжить чтение» в этом же меню. В Фокус всегда возвращает кнопка Трис.', 'demo' => 'hold'],
                    ]" />
                @endif
            @else
                @includeIf('components.partials.⚡navbar')
            @endif
        </footer>
        @endunless
        </div>
    @endif

<script src="https://telegram.org/js/telegram-web-app.js"></script>
    @livewireScripts
    @if(app()->environment('mobiledev'))
        <script src="{{ asset('js/tris-dev-widgets.js').'?v='.filemtime(public_path('js/tris-dev-widgets.js')) }}" defer data-navigate-once></script>
        <script src="{{ asset('js/tris-atmosphere.js').'?v='.filemtime(public_path('js/tris-atmosphere.js')) }}" defer data-navigate-once></script>
    @endif
    @if($trisMobileShell)
        <script src="{{ asset('js/tris-app-shell.js').'?v='.filemtime(public_path('js/tris-app-shell.js')) }}" defer data-navigate-once></script>
    @endif

    @if(auth()->user()?->isApproved() && $rolePreview->displayRole() === null)
        <span hidden data-tris-device-probe="{{ route('profile.devices.pending', [], false) }}" data-device-page="{{ route('profile.devices', [], false) }}"></span>
        <script src="{{ asset('js/tris-device-link.js').'?v='.filemtime(public_path('js/tris-device-link.js')) }}" defer data-navigate-once></script>
    @endif
</body>
</html>
