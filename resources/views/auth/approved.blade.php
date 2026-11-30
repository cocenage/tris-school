<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>TRIS — Доступ открыт</title>
    <link rel="stylesheet" href="{{ asset('css/tris-auth-wave.css').'?v='.filemtime(public_path('css/tris-auth-wave.css')) }}">
</head>
<body>
    <main class="tris-auth-document">
        <x-mobile.auth-wave :progress="100" state="approved" label="Доступ открыт" />
        <h1>Добро пожаловать!</h1>
        <p role="status">Заявка одобрена. Теперь вы можете работать в TRIS.</p>
        <a class="tris-auth-continue" id="tris-auth-continue" href="{{ route('page-home') }}">Перейти в приложение</a>
    </main>
    <script>
        (() => {
            const link = document.getElementById('tris-auth-continue');
            if (link) window.setTimeout(() => window.location.replace(link.href),
                window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 1400);
        })();
    </script>
</body>
</html>
