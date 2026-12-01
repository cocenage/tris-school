@php
    $badge = app(\App\Services\UserApplicationBadgeService::class)->label(auth()->id());
    $base = request()->routeIs('page-home.instructions*', 'knowledge.*');
    $checks = request()->routeIs('page-checks*', 'antigoccia.*', 'page-coachings*', 'page-profile.checks*', 'page-profile.all-checks', 'page-profile.staff-history', 'page-profile.employee-history');
    $requests = request()->routeIs('page-applications*', 'page-profile.applications');
    $home = request()->routeIs('page-home');
    $menu = ! ($base || $checks || $requests || $home);
@endphp
<nav class="tris-dock" data-tris-dock aria-label="Основная навигация">
    <div class="tris-dock-scroll">
        <div class="tris-dock-track">
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-home.instructions') }}" wire:navigate data-guide-target="academy-dock-base" aria-label="База" @if($base) aria-current="page" @endif>
                <x-mobile.dock-icon name="book-3" /><span class="tris-dock-label"><span>База</span></span>
            </a>
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-menu') }}" wire:navigate data-guide-target="academy-dock-menu" aria-label="Меню" @if($menu) aria-current="page" @endif>
                <x-mobile.dock-icon name="app" /><span class="tris-dock-label"><span>Меню</span></span>
            </a>
            <a class="tris-dock-pill tris-dock-brand" data-dock-route href="{{ route('page-home') }}" wire:navigate aria-label="Трис" @if($home) aria-current="page" @endif>
                <x-mobile.dock-icon name="tris" /><span class="tris-dock-label"><span>Трис</span></span>
            </a>
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-applications') }}" wire:navigate data-guide-target="academy-dock-requests" aria-label="Заявки" @if($requests) aria-current="page" @endif>
                <x-mobile.dock-icon name="clipboard" /><span class="tris-dock-label"><span>Заявки</span></span>
                @if($badge)<span class="tris-dock-badge" aria-label="Непрочитанные заявки: {{ $badge }}">{{ $badge }}</span>@endif
            </a>
            <a class="tris-dock-pill" data-dock-route href="{{ route('page-checks') }}" wire:navigate data-guide-target="academy-dock-checks" aria-label="Контроли" @if($checks) aria-current="page" @endif>
                <x-mobile.dock-icon name="approved" /><span class="tris-dock-label"><span>Контроли</span></span>
            </a>
        </div>
    </div>
</nav>
