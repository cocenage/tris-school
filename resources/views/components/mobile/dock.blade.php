@props(['showBadge' => true])
@php
    $badge = $showBadge ? app(\App\Services\UserApplicationBadgeService::class)->label(auth()->id()) : null;
    $base = request()->routeIs('page-home.instructions*', 'knowledge.*');
    $checks = request()->routeIs('page-checks*', 'antigoccia.*', 'page-coachings*', 'page-profile.checks*', 'page-profile.all-checks', 'page-profile.staff-history', 'page-profile.employee-history');
    $requests = request()->routeIs('page-applications*', 'page-profile.applications');
    $home = request()->routeIs('page-home') || (request()->routeIs('page-tasks') && request()->boolean('create'));
    $menu = ! ($base || $checks || $requests || $home);
    $quickUser = auth()->user();
    $quickEnabled = $quickUser?->isApproved() && $quickUser->is_active && !app(\App\Services\RolePreviewContext::class)->isActive();
    $quickRequests = $quickEnabled && in_array($quickUser->role, ['cleaner', 'supervisor', 'admin'], true);
    $quickChecks = $quickEnabled && in_array($quickUser->role, ['cleaner', 'supervisor', 'admin'], true);
    $quickHome = $quickEnabled && $quickUser->canManageTasks();
    $quickSearch = $quickEnabled && in_array($quickUser->role, ['cleaner', 'supervisor', 'admin'], true);
    $quickPeople = $quickSearch && $quickUser->canViewAllStaffActivity();
    $quickQuality = $quickSearch && !$quickPeople && \App\Services\QualityDepartment::canView($quickUser);
@endphp
<nav class="tris-dock" data-tris-dock aria-label="Основная навигация">
    <div class="tris-dock-scroll">
        <div class="tris-dock-track">
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-home.instructions') }}" wire:navigate aria-label="База" data-guide-target="academy-base" @if($base) aria-current="page" @endif>
                <x-mobile.dock-icon name="book-3" /><span class="tris-dock-label"><span>База</span></span>
            </a>
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-menu') }}" @unless($quickSearch) wire:navigate @endunless aria-label="Поиск" @if($quickSearch) data-dock-quick="tris-sheet-dockSearch" aria-haspopup="menu" aria-expanded="false" aria-keyshortcuts="Shift+F10" @endif data-guide-target="academy-search" @if($menu) aria-current="page" @endif>
                <x-mobile.dock-icon name="search" /><span class="tris-dock-label"><span>Поиск</span></span>
            </a>
            <a class="tris-dock-pill tris-dock-brand" data-dock-route href="{{ route('page-home') }}" @unless($quickHome) wire:navigate @endunless aria-label="Трис" @if($quickHome) data-dock-quick="tris-sheet-dockHome" aria-haspopup="menu" aria-expanded="false" aria-keyshortcuts="Shift+F10" @endif data-guide-target="academy-focus" @if($home) aria-current="page" @endif>
                <x-mobile.dock-icon name="tris" /><span class="tris-dock-label"><span>Трис</span></span>
            </a>
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-applications') }}" @unless($quickRequests) wire:navigate @endunless aria-label="Заявки" @if($quickRequests) data-dock-quick="tris-sheet-dockRequests" aria-haspopup="menu" aria-expanded="false" aria-keyshortcuts="Shift+F10" @endif data-guide-target="academy-requests" @if($requests) aria-current="page" @endif>
                <x-mobile.dock-icon name="clipboard" /><span class="tris-dock-label"><span>Заявки</span></span>
                @if($badge)<span class="tris-dock-badge" aria-label="Непрочитанные заявки: {{ $badge }}">{{ $badge }}</span>@endif
            </a>
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-checks') }}" @unless($quickChecks) wire:navigate @endunless aria-label="Контроли" @if($quickChecks) data-dock-quick="tris-sheet-dockChecks" aria-haspopup="menu" aria-expanded="false" aria-keyshortcuts="Shift+F10" @endif data-guide-target="academy-checks" @if($checks) aria-current="page" @endif>
                <x-mobile.dock-icon name="approved" /><span class="tris-dock-label"><span>Контроли</span></span>
            </a>
        </div>
    </div>
</nav>

@if($quickRequests)
    <div id="tris-sheet-dockRequests" class="tris-dock-quick-menu" data-dock-quick-menu role="menu" aria-label="Новая заявка" hidden>
        <div role="none">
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
            @php
                $quickControlItems = $quickUser->canViewAllStaffActivity() ? [
                    ['control', config('focus-v2.enabled') ? 'page-checks.control.focus-v2' : 'page-checks.control.focus', 'Контроль'],
                    ['coaching', 'page-coachings.create', 'Коучинг'],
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
        <a href="{{ route('page-tasks', ['create' => 1]) }}" role="menuitem" class="tris-dock-quick-item">
            <x-mobile.dock-icon name="approved" />
            <span>Создать задачу</span>
        </a>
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
            <x-heroicon-o-home-modern class="size-6 shrink-0" />
            <span>Квартиры</span>
        </a>
    </div>
@endif
