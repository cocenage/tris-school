@php
    $badge = app(\App\Services\UserApplicationBadgeService::class)->label(auth()->id());
    $base = request()->routeIs('page-home.instructions*', 'knowledge.*');
    $checks = request()->routeIs('page-checks*', 'page-coachings*', 'page-profile.checks*', 'page-profile.all-checks', 'page-profile.staff-history', 'page-profile.employee-history');
    $requests = request()->routeIs('page-applications*', 'page-profile.applications');
    $home = request()->routeIs('page-home');
    $menu = ! ($base || $checks || $requests || $home);
@endphp
<nav class="tris-dock" data-tris-dock aria-label="Основная навигация">
    <div class="tris-dock-scroll">
        <div class="tris-dock-track">
            <a class="tris-dock-pill" href="{{ route('page-home.instructions') }}" @if($base) aria-current="page" @endif>
                <x-mobile.dock-icon name="book-3" /><span>База</span>
            </a>
            <button type="button" class="tris-dock-pill" data-sheet-open="tris-sheet-dockMenu" aria-controls="tris-sheet-dockMenu" aria-haspopup="dialog" aria-expanded="false" @if($menu) aria-current="page" @endif>
                <x-mobile.dock-icon name="app" /><span>Меню</span>
            </button>
            <a class="tris-dock-pill tris-dock-brand" href="{{ route('page-home') }}" @if($home) aria-current="page" @endif>
                <x-mobile.dock-icon name="tris" /><span>Трис</span>
            </a>
            <a class="tris-dock-pill" href="{{ route('page-applications') }}" @if($requests) aria-current="page" @endif>
                <x-mobile.dock-icon name="clipboard" /><span>Заявки</span>
                @if($badge)<span class="tris-dock-badge" aria-label="Непрочитанные заявки: {{ $badge }}">{{ $badge }}</span>@endif
            </a>
            <a class="tris-dock-pill" href="{{ route('page-checks') }}" @if($checks) aria-current="page" @endif>
                <x-mobile.dock-icon name="approved" /><span>Контроли</span>
            </a>
        </div>
    </div>
</nav>
<x-mobile.bottom-sheet title="Меню" ref="dockMenu">
    <div class="divide-y divide-[#EEEEEE]">
        @foreach([
            ['page-profile','Профиль'],
            ['page-tasks','Календарь и задачи'],
            ['page-apartments','Квартиры'],
            ['knowledge.entities','База знаний'],
        ] as [$route, $label])
            <a href="{{ route($route) }}" class="flex min-h-14 items-center justify-between gap-3 text-[15px]">
                <span>{{ $label }}</span><x-heroicon-o-chevron-right class="size-4 text-[#858585]" />
            </a>
        @endforeach
        @can('view-academy-analytics')
            <a href="{{ route('page-analytics') }}" class="flex min-h-14 items-center justify-between gap-3 text-[15px]">
                <span>Аналитика</span><x-heroicon-o-chevron-right class="size-4 text-[#858585]" />
            </a>
        @endcan
    </div>
</x-mobile.bottom-sheet>
