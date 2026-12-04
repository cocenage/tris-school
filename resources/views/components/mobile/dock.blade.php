@props(['showBadge' => true])
@php
    $badge = $showBadge ? app(\App\Services\UserApplicationBadgeService::class)->label(auth()->id()) : null;
    $base = request()->routeIs('page-home.instructions*', 'knowledge.*');
    $checks = request()->routeIs('page-checks*', 'antigoccia.*', 'page-coachings*', 'page-profile.checks*', 'page-profile.all-checks', 'page-profile.staff-history', 'page-profile.employee-history');
    $requests = request()->routeIs('page-applications*', 'page-profile.applications');
    $home = request()->routeIs('page-home');
    $menu = ! ($base || $checks || $requests || $home);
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
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-applications') }}" wire:navigate aria-label="Заявки" data-guide-target="academy-requests" @if($requests) aria-current="page" @endif>
                <x-mobile.dock-icon name="clipboard" /><span class="tris-dock-label"><span>Заявки</span></span>
                @if($badge)<span class="tris-dock-badge" aria-label="Непрочитанные заявки: {{ $badge }}">{{ $badge }}</span>@endif
            </a>
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-checks') }}" wire:navigate aria-label="Контроли" data-guide-target="academy-checks" @if($checks) aria-current="page" @endif>
                <x-mobile.dock-icon name="approved" /><span class="tris-dock-label"><span>Контроли</span></span>
            </a>
        </div>
    </div>
</nav>
