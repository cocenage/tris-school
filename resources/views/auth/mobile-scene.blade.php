<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>TRIS Academy</title>
    @vite(['resources/css/app.css'])
    <link rel="stylesheet" href="{{ asset('css/tris-auth-scene.css').'?v='.filemtime(public_path('css/tris-auth-scene.css')) }}">
</head>
<body class="tris-auth-body">
    <main class="tris-auth-scene" data-auth-scene data-home="{{ route('page-home', [], false) }}" data-login="{{ route('landing.page', [], false) }}">
        <div class="tris-auth-sea" aria-hidden="true">
            <div class="tris-auth-swell"><div class="tris-auth-wave-one"></div><div class="tris-auth-wave-two"></div></div>
        </div>
        <div class="tris-auth-content" data-auth-content data-state="{{ $state }}">
            @include('auth.mobile-scene-content')
        </div>
        <div class="tris-auth-splash" aria-hidden="true"></div>
        <p class="tris-auth-notice" data-auth-notice role="status" aria-live="polite" hidden></p>
    </main>
    <script src="https://telegram.org/js/telegram-web-app.js"></script>
    <script src="{{ asset('js/tris-auth-scene.js').'?v='.filemtime(public_path('js/tris-auth-scene.js')) }}" defer></script>
    <script src="{{ asset('js/tris-native-telegram.js').'?v='.filemtime(public_path('js/tris-native-telegram.js')) }}" defer></script>
</body>
</html>
