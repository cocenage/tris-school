@php
    $panel = \Filament\Facades\Filament::getCurrentPanel();
    $dashboard = \App\Filament\Support\Dashboard::getUrl(panel: 'admin');
    $usersAllowed = \App\Filament\Resources\Users\UserResource::canViewAny();
    $users = $usersAllowed ? \App\Filament\Resources\Users\UserResource::getUrl(panel: 'admin') : null;
    $groups = $panel->getNavigation();
@endphp
@if(auth()->check() && $panel->getId() === 'admin')
<div data-tris-admin-dock x-data="{ search() { const input = document.querySelector('.fi-global-search input'); if (input) { input.focus(); input.scrollIntoView({block: 'nearest'}); } } }">
    <nav class="tris-admin-dock" aria-label="Навигация администратора">
        <button type="button" aria-haspopup="dialog" @click="$refs.menu.showModal()">
            <x-mobile.dock-icon name="app" /><span>Меню</span>
        </button>
        <a href="{{ $dashboard }}" @if(request()->routeIs('filament.admin.pages.dashboard')) aria-current="page" @endif>
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="4" fill="currentColor" opacity=".3"/><path d="M7 16v-4m5 4V8m5 8v-6" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/></svg><span>Инфопанель</span>
        </a>
        <a href="{{ route('page-home') }}" aria-label="Академия"><x-mobile.dock-icon name="tris" /><span>Академия</span></a>
        @if($usersAllowed)
            <a href="{{ $users }}" @if(request()->routeIs('filament.admin.resources.users.*')) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="16" cy="8" r="4" fill="currentColor" opacity=".3"/><path d="M13 13c5-2 10 1 10 7h-8z" fill="currentColor" opacity=".3"/><circle cx="8" cy="8" r="4" fill="currentColor"/><path d="M1 20v-2a7 7 0 0 1 14 0v2z" fill="currentColor"/></svg><span>Сотрудники</span>
            </a>
        @else
            <button type="button" disabled><span>Сотрудники</span></button>
        @endif
        <button type="button" @click="search()" aria-label="Глобальный поиск"><x-mobile.dock-icon name="search" /><span>Поиск</span></button>
    </nav>
    <dialog x-ref="menu" class="tris-admin-menu" aria-label="Все разделы" @click.self="$refs.menu.close()">
        <div class="tris-admin-menu-content">
            <header><strong>Меню</strong><button type="button" @click="$refs.menu.close()" aria-label="Закрыть">✕</button></header>
            @foreach($groups as $group)
                @if($group->getLabel())<h2>{{ $group->getLabel() }}</h2>@endif
                @foreach($group->getItems() as $item)
                    <a href="{{ $item->getUrl() }}" @if($item->shouldOpenUrlInNewTab()) target="_blank" rel="noopener noreferrer" @endif @if($item->isActive()) aria-current="page" @endif>{{ $item->getLabel() }}</a>
                    @foreach($item->getChildItems() as $child)
                        <a class="tris-admin-menu-child" href="{{ $child->getUrl() }}" @if($child->shouldOpenUrlInNewTab()) target="_blank" rel="noopener noreferrer" @endif>{{ $child->getLabel() }}</a>
                    @endforeach
                @endforeach
            @endforeach
        </div>
    </dialog>
</div>
@endif
