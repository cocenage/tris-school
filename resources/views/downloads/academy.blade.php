<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#DCEBFA">
    <title>Скачать TRIS Academy</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <style>
        *{box-sizing:border-box}html{font-family:Manrope,system-ui,-apple-system,sans-serif;color:#142C46;background:#DCEBFA}
        body{margin:0;min-height:100dvh;background:radial-gradient(ellipse at 70% 0%,#F2F9FF 0%,transparent 55%),linear-gradient(150deg,#83B9F2 0%,#CDE6FD 53%,#EAF4FD 100%);display:flex;justify-content:center}
        main{width:100%;max-width:480px;padding:24px 20px max(24px,env(safe-area-inset-bottom))}
        .back{display:inline-flex;align-items:center;gap:7px;min-height:44px;color:inherit;text-decoration:none;font-size:14px;font-weight:600}
        .brand{display:grid;place-items:center;padding:clamp(28px,8vh,80px) 0 24px;text-align:center}
        .tris-auth-brand{display:grid;justify-items:center;gap:10px;font-size:12px;letter-spacing:.08em;font-weight:650}
        .tris-auth-brand img{display:block;width:90px;height:90px;object-fit:contain}.tris-auth-brand span{display:none}
        h1{font-size:clamp(32px,9vw,44px);line-height:1.04;letter-spacing:-.055em;margin:19px 0 10px;font-weight:750}
        .brand p{margin:0;color:#44617A;font-size:15px;line-height:1.5}
        .mockup{display:block;width:100%;height:auto;border-radius:24px;margin:0 0 14px}
        .card{padding:20px;border-radius:24px;background:#FFFFFFD9}
        .meta{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:0 0 14px;font-size:14px;color:#526677}
        .meta strong{color:#142C46;font-size:15px}
        .action{display:flex;align-items:center;justify-content:center;gap:9px;min-height:54px;border-radius:999px;background:linear-gradient(135deg,#2373B9,#19558E);color:white;text-decoration:none;font-size:16px;font-weight:650;padding:12px;text-align:center}
        .pending{background:#EAF1F7;color:#526677}.info{font-size:13px;line-height:1.55;color:#526677;margin:14px 0 0}
        details{margin-top:16px;background:#FFFFFFB3;padding:16px 20px;border-radius:24px;font-size:14px;line-height:1.55}
        summary{cursor:pointer;font-weight:650}ol{padding-left:20px;margin:12px 0 0}li+li{margin-top:6px}
        footer{margin-top:24px;text-align:center;font-size:12px;color:#526677}
        a:focus-visible,summary:focus-visible{outline:2px solid #185B9A;outline-offset:4px}
    </style>
</head>
<body>
<main>
    @if(auth()->user()?->isApproved())
        <a class="back" href="{{ route('page-profile', [], false) }}" aria-label="Вернуться в профиль">← Профиль</a>
    @endif
    <header class="brand">
        @include('auth.mobile-scene-brand')
        <h1>TRIS Academy</h1>
        <p>Твой рабочий день — в одном приложении.</p>
    </header>
    @if(is_file(public_path('images/releases/academy-1.0-widget.webp')))
        <img class="mockup" src="{{ asset('images/releases/academy-1.0-widget.webp') }}" alt="TRIS Academy на Android" decoding="async">
    @endif
    <section class="card" aria-label="Скачать приложение для Android">
        <div class="meta"><strong>Android · {{ $version }}</strong>@if($available)<span>{{ str_replace('.', ',', (string) $sizeMb) }} МБ</span>@endif</div>
        @if($available)
            <a class="action" href="{{ route('academy.download.android', [], false) }}">Скачать для Android</a>
            <p class="info">Уже установлена Академия? Открой скачанный APK для обновления. Удалять прежнюю версию не нужно, если она подписана тем же ключом.</p>
        @else
            <div class="action pending" role="status">Скоро будет доступно</div>
            <p class="info">Загрузка появится здесь после публикации проверенной версии приложения.</p>
        @endif
    </section>
    @if($available)
        <details>
            <summary>Как установить приложение</summary>
            <ol>
                <li>Открой эту страницу в браузере телефона и скачай APK.</li>
                <li>Открой скачанный файл. Если Android запросит разрешение на установку приложений из этого источника, разреши её только для загрузки с официального сайта Академии.</li>
                <li>Установи приложение, открой его и войди в свой аккаунт. После установки можно снова отключить разрешение для этого источника.</li>
            </ol>
        </details>
    @endif
    <footer>TRIS Academy · Официальная страница загрузки</footer>
</main>
</body>
</html>
