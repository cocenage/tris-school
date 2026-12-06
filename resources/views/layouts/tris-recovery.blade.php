<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title') · TRIS Academy</title>
    @yield('head')
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { margin: 0; background: #F5F5F5; color: #2A1F1A; font: 500 15px/1.5 Manrope, system-ui, sans-serif; }
        .tris-recovery { width: min(100%, 520px); margin: 0 auto; min-height: 100vh; min-height: 100dvh; padding: max(42px, env(safe-area-inset-top, 0px)) 20px max(24px, env(safe-area-inset-bottom, 0px)); display: flex; flex-direction: column; gap: 20px; }
        .tris-recovery h1 { font-size: 32px; font-weight: 600; letter-spacing: -.045em; line-height: 1.2; margin: 0; }
        .tris-recovery h2 { font-size: 16px; font-weight: 650; margin: 0; }
        .tris-recovery p { margin: 0; overflow-wrap: anywhere; }
        .tris-recovery .muted { color: #777; font-size: 14px; }
        .tris-recovery .card { padding: 18px; border-radius: 24px; background: #fff; display: flex; flex-direction: column; gap: 12px; }
        .tris-recovery .actions { display: flex; gap: 8px; flex-wrap: wrap; }
        .tris-recovery .button { min-height: 46px; border-radius: 999px; border: 0; background: #fff; color: #2A1F1A; font: 600 14px/1.3 Manrope, system-ui, sans-serif; padding: 12px 18px; display: inline-flex; align-items: center; justify-content: center; text-align: center; text-decoration: none; cursor: pointer; touch-action: manipulation; }
        .tris-recovery .primary { color: #183C61; background: radial-gradient(ellipse at 50% -22%, #78B3F5 0%, #B9DCFB 58%, #E6F4FF 100%); }
        .tris-recovery .secondary { background: #F5F5F5; }
        .tris-recovery .button:focus-visible, .tris-recovery input:focus-visible { outline: 2px solid #317AB4; outline-offset: 3px; }
        .tris-recovery .back { width: 46px; padding: 0; flex: none; }
        .tris-recovery .back svg { width: 24px; height: 24px; }
        .tris-recovery .bottom { margin-top: auto; }
        .tris-recovery .error-number { font-size: clamp(86px, 23vw, 124px); letter-spacing: -.07em; font-weight: 700; line-height: .96; color: #111; font-variant-numeric: tabular-nums; }
        .tris-recovery .error-copy { display: flex; flex-direction: column; gap: 10px; max-width: 360px; }
        .tris-recovery .error-content { display: flex; flex-direction: column; justify-content: center; flex: 1; gap: 24px; }
        .tris-recovery .full { flex: 1; width: 100%; }
        .tris-recovery .code { display: block; min-width: 0; width: 100%; margin-top: 6px; background: #F5F5F5; border: 1px solid transparent; border-radius: 16px; padding: 12px 10px; color: #111; font: 600 24px/1.3 Manrope, system-ui, sans-serif; text-align: center; letter-spacing: .16em; font-variant-numeric: tabular-nums; }
        .tris-recovery label { display: block; font-size: 14px; }
        .tris-recovery .device-id { font-size: 26px; font-weight: 650; letter-spacing: .06em; font-variant-numeric: tabular-nums; }
        .tris-recovery .notice { color: #166534; background: #EAF6EC; border-radius: 18px; padding: 12px 15px; }
        .tris-recovery .danger { color: #9B1C1C; }
        .tris-recovery .card .button.secondary { color: #9B1C1C; }
    </style>
</head>
<body>
<main class="tris-recovery">
    @yield('content')
</main>
</body>
</html>
