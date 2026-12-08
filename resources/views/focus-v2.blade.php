@php
    $trisMobileShell = (app()->environment('mobiledev') || \App\Services\MobilePreview::active(request())) && auth()->user()?->isApproved();
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>Focus Control V2 · TRIS Academy</title>
    <x-ui.page-link-runtime />
    @include('mobile.push-bridge')
    @vite(['resources/css/app.css', 'resources/js/focus-v2/main.js'])
    @if($trisMobileShell)
        <link rel="stylesheet" href="{{ asset('css/tris-app-shell.css').'?v='.filemtime(public_path('css/tris-app-shell.css')) }}">
        <style>.tris-focus-shell :is(.tris-dock-pill,.tris-action-back) { background: #F5F5F5; }</style>
    @endif
</head>
<body class="bg-white">
    @if($trisMobileShell)
        <div class="tris-app-shell tris-focus-shell mx-auto flex h-[100dvh] w-full max-w-[768px] flex-col overflow-hidden bg-white" data-dock-autohide="false" data-bottom-fade="instruction">
            <main class="min-h-0 flex-1 overflow-y-auto bg-white" data-focus-scroll>
    @else
        <div class="flex justify-end px-4"><x-ui.copy-page-link :compact="true" /></div>
    @endif
    <div
        id="focus-v2-app"
        data-bootstrap-url="{{ route('page-checks.control.focus-v2.bootstrap', request()->filled('task') ? ['task' => request()->query('task')] : [], false) }}"
        data-draft-url="{{ route('page-checks.control.focus-v2.draft', [], false) }}"
        data-reset-url="{{ route('page-checks.control.focus-v2.reset', [], false) }}"
        data-session-url="{{ route('page-checks.control.focus-v2.session', [], false) }}"
        data-session-viewer-id="{{ auth()->id() }}"
        data-submit-url="{{ route('page-checks.control.focus-v2.submit', [], false) }}"
        data-review-status-url="{{ isset($reviewResponse) ? route('page-checks.control.focus-v2.result-media-status', $reviewResponse, false) : '' }}"
        data-media-start-url="{{ route('page-checks.control.focus-v2.media.start', [], false) }}"
        data-classic-url="{{ route('page-checks.control.focus') }}"
    >
        <div class="mx-auto max-w-2xl p-6 text-center text-sm text-slate-600">
            Загрузка Focus Control…
        </div>
    </div>
    <div id="focus-shared-media-viewer" x-data="controlMediaGallery" x-on:tris-focus-media-open="openItems($event.detail)">
        <x-mobile.media-viewer label="Галерея фото и видео" :download="false" :replace="true" />
    </div>
    @if($trisMobileShell)
            </main>
            <x-ui.toast />
            <div class="tris-bottom-fade" aria-hidden="true"></div>
            <footer class="shrink-0"><x-mobile.dock :show-badge="false" /></footer>
        </div>
        <script src="{{ asset('js/tris-app-shell.js').'?v='.filemtime(public_path('js/tris-app-shell.js')) }}" defer></script>
    @endif
</body>
</html>
