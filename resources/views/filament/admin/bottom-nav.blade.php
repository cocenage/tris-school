@php
    $panel = \Filament\Facades\Filament::getCurrentPanel();
    $dashboard = \App\Filament\Support\Dashboard::getUrl(panel: 'admin');
    $usersAllowed = \App\Filament\Resources\Users\UserResource::canViewAny();
    $users = $usersAllowed ? \App\Filament\Resources\Users\UserResource::getUrl(panel: 'admin') : null;
    $groups = $panel->getNavigation();
@endphp
@if(auth()->check() && $panel->getId() === 'admin')
<div data-tris-admin-dock x-data>
    <div class="tris-dock-scroll"><nav class="tris-dock-track" aria-label="Навигация администратора">
        <a class="tris-dock-pill" href="{{ route('page-home') }}" aria-label="Трис">
            <x-mobile.dock-icon name="tris" /><span class="tris-dock-label"><span>Трис</span></span>
        </a>
        <button class="tris-dock-pill" type="button" aria-label="Меню" :aria-expanded="$store.sidebar.isOpen" @click="$store.sidebar.isOpen ? $store.sidebar.close() : $store.sidebar.open($el)">
            <x-mobile.dock-icon name="app" /><span class="tris-dock-label"><span>Меню</span></span>
        </button>
        <a class="tris-dock-pill" href="{{ $dashboard }}" aria-label="Панель" data-dock-quick="tris-admin-panel-quick" aria-haspopup="menu" aria-expanded="false" data-dock-full-navigation @if(request()->routeIs('filament.admin.pages.dashboard')) aria-current="page" @endif>
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="4" fill="currentColor" opacity=".3"/><path d="M7 16v-4m5 4V8m5 8v-6" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/></svg><span class="tris-dock-label"><span>Панель</span></span>
        </a>
        @if($usersAllowed)
            <a class="tris-dock-pill" href="{{ $users }}" aria-label="Сотрудники" @if(request()->routeIs('filament.admin.resources.users.*')) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="16" cy="8" r="4" fill="currentColor" opacity=".3"/><path d="M13 13c5-2 10 1 10 7h-8z" fill="currentColor" opacity=".3"/><circle cx="8" cy="8" r="4" fill="currentColor"/><path d="M1 20v-2a7 7 0 0 1 14 0v2z" fill="currentColor"/></svg><span class="tris-dock-label"><span>Сотрудники</span></span>
            </a>
        @endif
    </nav></div>

    <div id="tris-admin-panel-quick" class="tris-dock-quick-menu" data-dock-quick-menu role="menu" aria-label="Быстрые переходы панели" hidden>
        <a href="{{ route('page-home') }}" data-dock-full-navigation role="menuitem" class="tris-dock-quick-item"><x-mobile.dock-icon name="tris" /><span>На сайт Трис</span></a>
    </div>
    @vite('resources/js/admin-dock.js')
</div>
@endif
