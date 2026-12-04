<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}"><title>TRIS Academy</title>
<x-ui.page-link-runtime />
@vite(['resources/css/app.css'])
<link rel="stylesheet" href="{{ asset('css/tris-auth-scene.css').'?v='.filemtime(public_path('css/tris-auth-scene.css')) }}">
</head>
<body class="tris-auth-body">
<main class="tris-auth-scene">
<div class="tris-auth-sea" aria-hidden="true"><div class="tris-auth-swell"><div class="tris-auth-wave-one"></div><div class="tris-auth-wave-two"></div></div></div>
<div class="tris-auth-content" data-state="welcome">
<div class="tris-auth-middle">@include('auth.mobile-scene-brand')<h1>Твой рабочий день.<br>Всё под рукой.</h1></div>
<div class="tris-auth-actions">
<button id="preview-telegram" class="tris-auth-button tris-auth-primary" type="button" disabled>Войти через Telegram</button>
<p id="preview-status" class="tris-auth-status" role="status" aria-live="polite"></p>
<a class="tris-auth-button tris-auth-secondary" href="{{ route('access.connect') }}">Войти по TRIS ID</a>
</div></div></main>
<script src="{{ asset('js/tris-preview-login.js').'?v='.filemtime(public_path('js/tris-preview-login.js')) }}" defer></script>
</body></html>
