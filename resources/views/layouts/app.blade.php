@php
    $trisAuthScreen = app()->environment('mobiledev') && request()->routeIs('landing.page', 'access.pending', 'access.rejected');
    $trisWelcomeScreen = $trisAuthScreen && request()->routeIs('landing.page') && ! auth()->check();
    $trisMobileShell = (app()->environment('mobiledev') || \App\Services\MobilePreview::active(request())) && auth()->user()?->isApproved();
    $trisImmersive = request()->routeIs('page-home.instructions.single', 'page-checks.control*', 'page-apartments', 'page-apartments.show');
    $trisBottomFade = match (true) {
        request()->routeIs('page-apartments.show') => 'instruction',
        request()->routeIs('page-applications', 'page-applications.*', 'page-apartments', 'page-users', 'page-users.show', 'page-profile', 'page-quality-department', 'page-shift-plan') => 'requests',
        request()->routeIs('page-home.instructions.single') => 'instruction',
        request()->routeIs('page-home.instructions', 'page-home.instructions.category') => 'knowledge',
        request()->routeIs('page-menu') => 'menu',
        request()->routeIs('page-checks') => 'checks',
        request()->routeIs('page-profile.checks.result', 'page-coachings.show', 'antigoccia.show') => 'requests',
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
    @endif
    <x-ui.page-link-runtime />
    @unless($previewRoleLabel)
        @include('mobile.push-bridge')
    @endunless

        <style>
            #loader-preview-overlay {
                position: fixed;
                inset: 0;
                z-index: 2147483647;
                display: grid;
                place-items: center;
                padding: max(0px, env(safe-area-inset-top)) max(0px, env(safe-area-inset-right)) max(0px, env(safe-area-inset-bottom)) max(0px, env(safe-area-inset-left));
                background: transparent;
                opacity: 0;
                visibility: hidden;
                pointer-events: none;
                transition: opacity 250ms ease, visibility 0s linear 250ms;
            }

            #loader-preview-overlay.is-active {
                opacity: 1;
                visibility: visible;
                pointer-events: auto;
                transition: opacity 250ms ease;
            }

            #loader-preview-overlay.is-dismissing {
                opacity: 0;
                visibility: hidden;
                pointer-events: none;
                transition: opacity 250ms ease, visibility 0s linear 250ms;
            }

            #loader-preview-overlay img {
                display: block;
                width: min(128px, 40vw);
                height: auto;
            }

            @media (prefers-reduced-motion: reduce) {
                #loader-preview-overlay,
                #loader-preview-overlay.is-active,
                #loader-preview-overlay.is-dismissing {
                    transition: none;
                }
            }
        </style>
</head>

<body class="{{ request()->routeIs('page-home.instructions.single') ? 'bg-white' : 'bg-[#FAFAFA]' }} text-[#111]">
    @if(app()->environment('mobiledev') && auth()->user()?->isApproved() && !$previewRoleLabel)
        <span hidden data-tris-widget-session></span>
    @endif
    @if($trisWelcomeScreen)
        <main class="tris-auth-viewport">{{ $slot }}</main>
    @else
        <div id="loader-preview-overlay" aria-hidden="true">
            <img src="{{ asset('assets/loaders/tris_academy_canvas_preview.gif') }}" alt="" width="128" height="128" fetchpriority="high">
        </div>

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
        @elseif($trisMobileShell && request()->routeIs('antigoccia.index') && ($returnApartment = \App\Services\Apartments\ApartmentReturn::resolve(request()->query('fromApartment'))))
            <x-mobile.page-action-bar :back="route('page-apartments.show', $returnApartment)" class="tris-article-actions" />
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
    @endif
    @if($trisMobileShell)
        <script src="{{ asset('js/tris-app-shell.js').'?v='.filemtime(public_path('js/tris-app-shell.js')) }}" defer data-navigate-once></script>
    @endif

        <script>
            (() => {
                const overlay = document.getElementById('loader-preview-overlay');
                const image = overlay?.querySelector('img');

                @if($trisMobileShell && request()->routeIs('page-home'))
                try {
                    const handoff = Number(sessionStorage.getItem('tris-auth-handoff'));
                    sessionStorage.removeItem('tris-auth-handoff');
                    if (handoff > Date.now() - 15000 && handoff <= Date.now()
                        && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                        overlay?.remove();
                        window.__trisLoaderStarted = true;
                        window.__trisLoaderCompleted = true;
                        const veil = document.createElement('div');
                        veil.setAttribute('aria-hidden', 'true');
                        veil.style.cssText = 'position:fixed;inset:0;background:#fff;z-index:2147483647;pointer-events:none;transition:opacity 420ms ease-out';
                        document.body.append(veil);
                        requestAnimationFrame(() => requestAnimationFrame(() => { veil.style.opacity = '0'; }));
                        setTimeout(() => veil.remove(), 600);
                        return;
                    }
                } catch (_) {}
                @endif

                if (!overlay || !image || window.__trisLoaderStarted) {
                    overlay?.remove();
                    return;
                }

                window.__trisLoaderStarted = true;

                let dismissed = false;
                let revealTimer;
                let safetyTimer;

                const dismiss = () => {
                    if (dismissed) {
                        return;
                    }

                    dismissed = true;
                    window.__trisLoaderCompleted = true;
                    window.clearTimeout(safetyTimer);
                    window.clearTimeout(revealTimer);
                    overlay.classList.remove('is-active');
                    overlay.classList.add('is-dismissing');
                    overlay.setAttribute('aria-hidden', 'true');
                    window.setTimeout(() => overlay.remove(), 250);
                };

                safetyTimer = window.setTimeout(dismiss, 8000);

                if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                    dismiss();
                    return;
                }

                image.addEventListener('error', dismiss, { once: true });
                const reveal = () => {
                    if (!dismissed && image.complete && image.naturalWidth > 0 && document.readyState !== 'complete') {
                        overlay.classList.add('is-active');
                    }
                };
                image.addEventListener('load', reveal, { once: true });
                revealTimer = window.setTimeout(reveal, 150);
                window.addEventListener('load', dismiss, { once: true });
                document.addEventListener('livewire:navigating', dismiss, { once: true });
                document.addEventListener('livewire:navigated', () => {
                    if (window.__trisLoaderCompleted) document.getElementById('loader-preview-overlay')?.remove();
                });
                if (document.readyState === 'complete' || (image.complete && image.naturalWidth === 0)) dismiss();
            })();
        </script>
</body>
</html>
