<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#0754a0">
    <title>Скачать TRIS Academy</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    @vite(['resources/css/app.css'])
    <link rel="stylesheet" href="{{ asset('css/tris-auth-scene.css').'?v='.filemtime(public_path('css/tris-auth-scene.css')) }}">
</head>
<body class="tris-auth-body">
<main class="tris-auth-scene">
    <div class="tris-auth-sea" aria-hidden="true"><div class="tris-auth-swell"><div class="tris-auth-wave-one"></div><div class="tris-auth-wave-two"></div></div></div>
    <div class="tris-auth-content tris-download" data-state="download">
        @if(auth()->user()?->isApproved())
            <div class="tris-download-nav">
                <a class="tris-download-back" href="{{ route('page-profile', [], false) }}" aria-label="Вернуться в профиль"><x-heroicon-o-arrow-left /> Профиль</a>
            </div>
        @endif
        <header class="tris-auth-middle tris-download-intro">
            @include('auth.mobile-scene-brand')
            <h1>Скачать приложение</h1>
            <p>Твой рабочий день.<br>Всё под рукой.</p>
            @if(is_file(public_path('images/releases/academy-1.0-widget.webp')))
                <img class="tris-download-promo" src="{{ asset('images/releases/academy-1.0-widget.webp') }}" alt="TRIS Academy на Android" decoding="async">
            @else
                <div class="tris-download-symbol" aria-hidden="true"><x-heroicon-o-device-phone-mobile /></div>
            @endif
        </header>
        <section class="tris-auth-actions" aria-label="Скачать приложение для Android">
            <div class="tris-download-meta">
                <span>Android · {{ $version }}</span>
                @if($available)<span>{{ str_replace('.', ',', (string) $sizeMb) }} МБ</span>@endif
            </div>
            @if($available)
                <a class="tris-auth-button tris-auth-primary" href="{{ route('academy.download.android', [], false) }}"><x-heroicon-o-arrow-down-tray /> Скачать для Android</a>
                <details class="tris-download-help">
                    <summary>Как установить приложение <x-heroicon-o-chevron-down /></summary>
                    <ol>
                        <li>Открой страницу в браузере телефона и скачай APK.</li>
                        <li>Открой файл. Если Android запросит разрешение на установку из этого источника, разреши её только для загрузки с официального сайта Академии.</li>
                        <li>Установи приложение и войди в аккаунт. После установки разрешение можно отключить.</li>
                    </ol>
                    <p>Для обновления не нужно удалять прежнюю версию, если она подписана тем же ключом.</p>
                </details>
            @else
                <button class="tris-auth-button tris-auth-primary tris-download-pending" type="button" disabled>Скоро будет доступно</button>
                <p class="tris-download-notice" role="status">Загрузка появится после публикации проверенной версии приложения.</p>
            @endif
        </section>
        <footer class="tris-download-footer">Официальная страница загрузки TRIS Academy</footer>
    </div>
</main>
</body>
</html>
