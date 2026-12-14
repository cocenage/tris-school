@php
    $signedIn = auth()->user()?->isApproved();
@endphp

@if($signedIn)
    @component('layouts.app')

        @include('downloads.academy-content')
        <x-mobile.page-action-bar class="tris-download-actions" :back="route('page-profile')">
            @if($available)
                <a class="tris-action-primary" href="{{ route('academy.download.android') }}" download>Скачать приложение</a>
            @endif
        </x-mobile.page-action-bar>
    @endcomponent
@else
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>Скачать Академию</title>
    @vite('resources/css/app.css')
</head>
<body style="background:#F3F3F3;color:#171717">
    <main style="max-width:768px;margin:auto;padding-bottom:100px">
        @include('downloads.academy-content')
    </main>
    <div style="position:fixed;bottom:0;left:0;right:0;padding:16px;background:#F3F3F3">
        @if($available)
            <a href="{{ route('academy.download.android') }}" download style="display:block;max-width:500px;margin:auto;background:#213259;color:white;text-align:center;padding:16px;border-radius:100px;font-weight:600">Скачать для Android</a>
        @endif
    </div>
</body>
</html>
@endif
