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
    $quickRequests = $quickEnabled && $quickUser->role === 'cleaner';
    $quickChecks = $quickEnabled && in_array($quickUser->role, ['cleaner', 'supervisor', 'admin'], true);
@endphp
<nav class="tris-dock" data-tris-dock aria-label="Основная навигация">
    <div class="tris-dock-scroll">
        <div class="tris-dock-track">
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-home.instructions') }}" wire:navigate aria-label="База" data-guide-target="academy-base" @if($base) aria-current="page" @endif>
                <x-mobile.dock-icon name="book-3" /><span class="tris-dock-label"><span>База</span></span>
            </a>
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-menu') }}" wire:navigate aria-label="Поиск" data-guide-target="academy-search" @if($menu) aria-current="page" @endif>
                <x-mobile.dock-icon name="search" /><span class="tris-dock-label"><span>Поиск</span></span>
            </a>
            <a class="tris-dock-pill tris-dock-brand" data-dock-route href="{{ route('page-home') }}" wire:navigate aria-label="Трис" data-guide-target="academy-focus" @if($home) aria-current="page" @endif>
                <x-mobile.dock-icon name="tris" /><span class="tris-dock-label"><span>Трис</span></span>
            </a>
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-applications') }}" wire:navigate aria-label="Заявки" @if($quickRequests) data-dock-quick="tris-sheet-dockRequests" aria-haspopup="dialog" aria-keyshortcuts="Shift+F10" @endif data-guide-target="academy-requests" @if($requests) aria-current="page" @endif>
                <x-mobile.dock-icon name="clipboard" /><span class="tris-dock-label"><span>Заявки</span></span>
                @if($badge)<span class="tris-dock-badge" aria-label="Непрочитанные заявки: {{ $badge }}">{{ $badge }}</span>@endif
            </a>
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-checks') }}" wire:navigate aria-label="Контроли" @if($quickChecks) data-dock-quick="tris-sheet-dockChecks" aria-haspopup="dialog" aria-keyshortcuts="Shift+F10" @endif data-guide-target="academy-checks" @if($checks) aria-current="page" @endif>
                <x-mobile.dock-icon name="approved" /><span class="tris-dock-label"><span>Контроли</span></span>
            </a>
        </div>
    </div>
</nav>

@if($quickRequests)
    <x-mobile.bottom-sheet title="Новая заявка" ref="dockRequests" compact-typography>
        <div class="divide-y divide-[#EAEAEA]">
            @foreach([
                ['day_off', 'page-applications.weekend', 'Запрос выходного'],
                ['vacation', 'page-applications.vacation', 'Заявка на отпуск'],
                ['salary', 'page-applications.salary', 'Вопрос по зарплате'],
                ['schedule', 'page-applications.schedule', 'Вопрос по графику работы'],
                ['inventory', 'page-applications.inventory', 'Запрос инвентаря'],
                ['feedback', 'page-applications.feedback', 'Обратная связь'],
            ] as [$type, $route, $label])
                <a href="{{ route($route) }}" class="tris-mobile-press flex min-h-16 items-center gap-3 py-3 text-[#2A1F1A]">
                    <span class="grid size-11 shrink-0 place-items-center rounded-2xl bg-[#F5F5F5]"><x-mobile.request-icon :type="$type" /></span>
                    <span class="flex-1 text-[15px] font-medium">{{ $label }}</span>
                    <x-heroicon-o-chevron-right class="size-5 text-[#777777]" />
                </a>
            @endforeach
        </div>
    </x-mobile.bottom-sheet>
@endif
@if($quickChecks)
    <x-mobile.bottom-sheet title="Новая проверка" ref="dockChecks" compact-typography>
        <div class="divide-y divide-[#EAEAEA]">
            @php
                $quickControlItems = $quickUser->canViewAllStaffActivity() ? [
                    ['control', config('focus-v2.enabled') ? 'page-checks.control.focus-v2' : 'page-checks.control.focus', 'Контроль'],
                    ['coaching', 'page-coachings.create', 'Коучинг'],
                ] : [];
                $quickControlItems[] = ['anti', 'antigoccia.index', 'Антикапля'];
            @endphp
            @foreach($quickControlItems as [$kind, $route, $label])
                <a href="{{ route($route) }}" class="tris-mobile-press flex min-h-16 items-center gap-3 py-3 text-[#2A1F1A]">
                    <x-controls.history-icon :type="$kind" />
                    <span class="flex-1 text-[15px] font-medium">{{ $label }}</span>
                    <x-heroicon-o-chevron-right class="size-5 text-[#777777]" />
                </a>
            @endforeach
        </div>
    </x-mobile.bottom-sheet>
@endif
