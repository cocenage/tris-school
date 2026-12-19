@props(['showBadge' => true])
@php
    $notificationPreview = app(\App\Services\RolePreviewContext::class)->displayRole() !== null;
    $badge = $showBadge && !$notificationPreview ? app(\App\Services\UserApplicationBadgeService::class)->label(auth()->id()) : null;
    $base = request()->routeIs('page-home.instructions*', 'knowledge.*');
    $checks = request()->routeIs('page-checks*', 'tea.*', 'antigoccia.*', 'page-coachings*', 'page-profile.checks*', 'page-profile.all-checks', 'page-profile.staff-history', 'page-profile.employee-history');
    $requests = request()->routeIs('page-applications*', 'page-profile.applications');
    $home = request()->routeIs('page-home', 'page-shift-plan') || (request()->routeIs('page-tasks') && request()->boolean('create'));
    $menu = ! ($base || $checks || $requests || $home);
    $quickUser = auth()->user();
    $quickEnabled = $quickUser?->isApproved() && $quickUser->is_active && !app(\App\Services\RolePreviewContext::class)->isActive();
    $quickRequests = $quickEnabled && in_array($quickUser->role, ['cleaner', 'supervisor', 'admin'], true);
    $quickChecks = $quickEnabled && in_array($quickUser->role, ['cleaner', 'supervisor', 'admin'], true);
    $quickHome = $quickEnabled && in_array($quickUser->role, ['cleaner', 'supervisor', 'admin'], true);
    $quickCreateTask = $quickHome && $quickUser->canManageTasks();
    $quickAdminPanel = $quickHome && $quickUser->role === 'admin';
    $quickSupervisorPanel = $quickHome && $quickUser->role === 'supervisor'
        && $quickUser->canAccessPanel(\Filament\Facades\Filament::getPanel('education'));
    $quickSearch = $quickEnabled && in_array($quickUser->role, ['cleaner', 'supervisor', 'admin'], true);
    $quickPeople = $quickSearch && $quickUser->canViewAllStaffActivity();
    $quickQuality = $quickSearch && !$quickPeople && \App\Services\QualityDepartment::canView($quickUser);
    // Quick shortcuts are optional: their data must never block rendering the shell.
    // Report failures to Laravel's log, while preserving all normal navigation.
    $resumeControl = $quickChecks
        ? rescue(fn () => app(\App\Services\DockResume::class)->control($quickUser), null) : null;
    $resumeRequests = $quickRequests
        ? rescue(fn () => app(\App\Services\DockResume::class)->requests($quickUser), []) : [];
    // Resume indicators are useful only when their destination is not already open.
    $resumePath = fn ($resume) => trim((string) parse_url($resume['url'], PHP_URL_PATH), '/');
    $onResumeControl = $resumeControl && $resumePath($resumeControl) === request()->path();
    $hasOtherResumeRequests = collect($resumeRequests)->contains(fn ($resume) => $resumePath($resume) !== request()->path());
    $quickBase = $quickSearch;
    $quickCategories = $quickBase
        ? rescue(fn () => app(\App\Services\DockResume::class)->categories(), collect()) : collect();
@endphp
<nav class="tris-dock" data-tris-dock @if($quickBase) data-dock-resume-user="{{ $quickUser->getKey() }}" @endif aria-label="Основная навигация">
    <div class="tris-dock-scroll">
        <div class="tris-dock-track">
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-home.instructions') }}" @unless($quickBase) wire:navigate @endunless aria-label="База" @if($quickBase) data-dock-quick="tris-sheet-dockBase" aria-haspopup="menu" aria-expanded="false" aria-keyshortcuts="Shift+F10" @endif data-guide-target="academy-base" @if($base) aria-current="page" @endif>
                <x-mobile.dock-icon name="book-3" /><span class="tris-dock-label"><span>База</span></span>
                @if($quickBase)<span class="tris-dock-resume-dot" data-dock-reading-dot hidden aria-label="Есть недочитанная инструкция"></span>@endif
            </a>
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-menu') }}" data-tris-menu-entry @unless($quickSearch) wire:navigate @endunless aria-label="Меню" @if($quickSearch) data-dock-quick="tris-sheet-dockSearch" aria-haspopup="menu" aria-expanded="false" aria-keyshortcuts="Shift+F10" @endif data-guide-target="academy-search" @if($menu) aria-current="page" @endif>
                <x-mobile.dock-icon name="app" /><span class="tris-dock-label"><span>Меню</span></span>
            </a>
            <a class="tris-dock-pill tris-dock-brand" data-dock-route href="{{ route('page-home') }}" @unless($quickHome) wire:navigate @endunless aria-label="Трис" @if($quickHome) data-dock-quick="tris-sheet-dockHome" aria-haspopup="menu" aria-expanded="false" aria-keyshortcuts="Shift+F10" @endif data-guide-target="academy-focus" @if($home) aria-current="page" @endif>
                <x-mobile.dock-icon name="tris" /><span class="tris-dock-label"><span>Трис</span></span>
            </a>
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-applications') }}" @unless($quickRequests) wire:navigate @endunless aria-label="Заявки" @if($quickRequests) data-dock-quick="tris-sheet-dockRequests" aria-haspopup="menu" aria-expanded="false" aria-keyshortcuts="Shift+F10" @endif data-guide-target="academy-requests" @if($requests) aria-current="page" @endif>
                <x-mobile.dock-icon name="clipboard" /><span class="tris-dock-label"><span>Заявки</span></span>
                @if($hasOtherResumeRequests)<span class="tris-dock-resume-dot" aria-label="Есть черновик заявки"></span>@endif
                @if(!$notificationPreview && ($quickEnabled || $badge))<span class="tris-dock-badge" @if($quickEnabled) data-tris-request-badge data-summary-url="{{ route('focus.notifications.summary', [], false) }}" @endif @unless($badge) hidden @endunless aria-label="Непрочитанные заявки: {{ $badge ?? 0 }}">{{ $badge }}</span>@endif
            </a>
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-checks') }}" @unless($quickChecks) wire:navigate @endunless aria-label="Контроли" @if($quickChecks) data-dock-quick="tris-sheet-dockChecks" aria-haspopup="menu" aria-expanded="false" aria-keyshortcuts="Shift+F10" @endif data-guide-target="academy-checks" @if($checks) aria-current="page" @endif>
                <x-mobile.dock-icon name="approved" /><span class="tris-dock-label"><span>Контроли</span></span>
                @if($resumeControl && !$onResumeControl)<span class="tris-dock-resume-dot" aria-label="Есть черновик контроля"></span>@endif
                <span class="tris-dock-upload" data-dock-upload hidden role="status" aria-live="polite">
                    <svg class="tris-dock-upload-ring" viewBox="0 0 40 40" fill="none" aria-hidden="true">
                        <circle class="tris-dock-upload-track" cx="20" cy="20" r="17" stroke-width="2.5"/>
                        <circle class="tris-dock-upload-progress" data-dock-upload-progress cx="20" cy="20" r="17" pathLength="100" stroke-width="2.5" stroke-dasharray="0 100" stroke-linecap="round" transform="rotate(-90 20 20)"/>
                    </svg>
                </span>
            </a>
        </div>
    </div>
</nav>

@if($quickRequests)
    <div id="tris-sheet-dockRequests" class="tris-dock-quick-menu" data-dock-quick-menu role="menu" aria-label="Новая заявка" hidden>
        <div role="none">
            @foreach($resumeRequests as $resume)
                <a href="{{ $resume['url'] }}" role="menuitem" class="tris-dock-quick-item tris-dock-resume-item">
                    <span class="tris-dock-quick-icon"><x-mobile.request-icon :type="$resume['type']" /></span>
                    <span><strong>Продолжить заявку</strong><small>{{ $resume['label'] }}</small></span>
                </a>
            @endforeach
            @if(count($resumeRequests))<div class="tris-dock-quick-divider" role="separator"></div>@endif
            @foreach([
                ['day_off', 'page-applications.weekend', 'Запрос выходного'],
                ['vacation', 'page-applications.vacation', 'Заявка на отпуск'],
                ['salary', 'page-applications.salary', 'Вопрос по зарплате'],
                ['schedule', 'page-applications.schedule', 'Вопрос по графику работы'],
                ['inventory', 'page-applications.inventory', 'Запрос инвентаря'],
                ['feedback', 'page-applications.feedback', 'Обратная связь'],
            ] as [$type, $route, $label])
                <a href="{{ route($route) }}" role="menuitem" class="tris-dock-quick-item">
                    <span class="tris-dock-quick-icon"><x-mobile.request-icon :type="$type" /></span>
                    <span>{{ $label }}</span>
                </a>
            @endforeach
        </div>
    </div>
@endif
@if($quickChecks)
    <div id="tris-sheet-dockChecks" class="tris-dock-quick-menu" data-dock-quick-menu role="menu" aria-label="Новая проверка" hidden>
        <div role="none">
            @if($resumeControl)
                <a href="{{ $resumeControl['url'] }}" role="menuitem" class="tris-dock-quick-item tris-dock-resume-item">
                    <svg viewBox="0 0 32 32" aria-hidden="true"><circle cx="16" cy="16" r="13" fill="none" stroke="#E4E4E4" stroke-width="2.5"/><circle cx="16" cy="16" r="13" fill="none" stroke="#78B3F5" stroke-width="2.5" pathLength="100" stroke-dasharray="{{ $resumeControl['percent'] ?? 0 }} 100" transform="rotate(-90 16 16)" stroke-linecap="round"/><path d="m13 11 8 5-8 5z" fill="currentColor"/></svg>
                    <span><strong>Продолжить контроль</strong><small>{{ $resumeControl['label'] }}</small></span>
                </a>
                <div class="tris-dock-quick-divider" role="separator"></div>
            @endif
            @php
                $quickControlItems = $quickUser->canViewAllStaffActivity() ? [
                    ['control', config('focus-v2.enabled') ? 'page-checks.control.focus-v2' : 'page-checks.control.focus', 'Контроль'],
                    ['coaching', 'page-coachings.create', 'Коучинг'],
                    ['tea', 'tea.create', 'Чаепитие'],
                ] : [];
                $quickControlItems[] = ['anti', 'antigoccia.index', 'Антикапля'];
            @endphp
            @foreach($quickControlItems as [$kind, $route, $label])
                <a href="{{ route($route) }}" role="menuitem" class="tris-dock-quick-item">
                    <x-controls.history-icon :type="$kind" />
                    <span>{{ $label }}</span>
                </a>
            @endforeach
        </div>
    </div>
@endif

@if($quickHome)
    <div id="tris-sheet-dockHome" class="tris-dock-quick-menu" data-dock-quick-menu role="menu" aria-label="Быстрые действия Фокуса" hidden>
        @if($quickCreateTask)
            <a href="{{ route('page-tasks', ['create' => 1]) }}" role="menuitem" class="tris-dock-quick-item">
                <x-mobile.dock-icon name="approved" />
                <span>Создать задачу</span>
            </a>
        @endif
        <a href="{{ route('page-profile') }}" role="menuitem" class="tris-dock-quick-item">
            <x-mobile.profile-data-icon name="user" />
            <span>Профиль</span>
        </a>
        @if($quickAdminPanel)
            <a href="{{ url('/admin') }}" data-dock-full-navigation role="menuitem" class="tris-dock-quick-item">
                <x-mobile.profile-data-icon name="cog-6-tooth" />
                <span>Админ-панель</span>
            </a>
        @elseif($quickSupervisorPanel)
            <a href="{{ url('/admin/supervisor') }}" data-dock-full-navigation role="menuitem" class="tris-dock-quick-item">
                <x-mobile.profile-data-icon name="academic-cap" />
                <span>Панель супервайзера</span>
            </a>
        @endif
    </div>
@endif
@if($quickSearch)
    <div id="tris-sheet-dockSearch" class="tris-dock-quick-menu" data-dock-quick-menu role="menu" aria-label="Быстрый переход к справочникам" hidden>
        @if($quickPeople)
            <a href="{{ route('page-users') }}" role="menuitem" class="tris-dock-quick-item">
                <x-mobile.profile-data-icon name="team" />
                <span>Пользователи</span>
            </a>
        @elseif($quickQuality)
            <a href="{{ route('page-quality-department') }}" role="menuitem" class="tris-dock-quick-item">
                <x-mobile.profile-data-icon name="team" />
                <span>Отдел качества</span>
            </a>
        @endif
        <a href="{{ route('page-apartments') }}" role="menuitem" class="tris-dock-quick-item">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" opacity=".3" d="M3 10 12 3l9 7v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path fill="currentColor" d="M10 14h4a1 1 0 0 1 1 1v6H9v-6a1 1 0 0 1 1-1zM2.4 10.8a1 1 0 0 1 .2-1.4l8.8-7a1 1 0 0 1 1.2 0l8.8 7a1 1 0 0 1-1.2 1.6L12 4.5l-8.2 6.5a1 1 0 0 1-1.4-.2z"/></svg>
            <span>Квартиры</span>
        </a>
    </div>
@endif

@if($quickBase)
    <div id="tris-sheet-dockBase" class="tris-dock-quick-menu" data-dock-quick-menu role="menu" aria-label="Быстрые действия базы" hidden>
        <a href="{{ route('page-home.instructions') }}" data-dock-reading-resume role="menuitem" class="tris-dock-quick-item tris-dock-resume-item" hidden>
            <x-mobile.dock-icon name="book-3" />
            <span><strong>Продолжить чтение</strong><small data-dock-reading-title></small></span>
        </a>
        <div data-dock-reading-divider class="tris-dock-quick-divider" role="separator" hidden></div>
        @foreach($quickCategories as $category)
            <a href="{{ route('page-home.instructions.category', $category->slug) }}" role="menuitem" class="tris-dock-quick-item">
                <x-mobile.dock-icon name="book-3" />
                <span>{{ $category->title }}</span>
            </a>
        @endforeach
    </div>
@endif
