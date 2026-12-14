<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#0754a0">
    <title>Войти по TRIS ID · TRIS Academy</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    @vite(['resources/css/app.css'])
    <link rel="stylesheet" href="{{ asset('css/tris-auth-scene.css').'?v='.filemtime(public_path('css/tris-auth-scene.css')) }}">
</head>
<body class="tris-auth-body">
    <main class="tris-auth-scene">
        <div class="tris-auth-sea" aria-hidden="true"><div class="tris-auth-swell"><div class="tris-auth-wave-one"></div><div class="tris-auth-wave-two"></div></div></div>
        <div class="tris-auth-content" data-state="connect">
            @include('auth.mobile-scene-connect')
        </div>
    </main>
    <script>
        (() => {
            const claim = document.getElementById('claim');
            if (!claim) return;
            let timer;
            const schedule = () => {
                clearTimeout(timer);
                if (!document.hidden) timer = setTimeout(() => claim.requestSubmit(), 5000);
            };
            claim.addEventListener('submit', () => clearTimeout(timer));
            document.addEventListener('visibilitychange', schedule);
            schedule();
        })();
    </script>
</body>
</html>
