<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Релизы приложения · TRIS Academy</title>
    @vite('resources/css/app.css')
</head>
<body class="bg-gray-50 text-gray-900">
<main class="mx-auto max-w-4xl space-y-6 p-6">
    <a class="text-sm underline" href="{{ url('/admin') }}">← Админка</a>
    <h1 class="text-2xl font-semibold">Релизы приложения</h1>
    @if($errors->any())
        <ul class="rounded-xl bg-red-50 p-4 text-red-800" role="alert">
            @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif
    <form class="grid gap-4 rounded-xl bg-white p-5 shadow-sm" id="new-release"
          action="{{ route('academy.releases.store') }}" method="POST" enctype="multipart/form-data">
        @csrf
        <h2 class="text-lg font-semibold">Новый черновик</h2>
        <div class="grid gap-4 sm:grid-cols-3">
            <label>Версия <input class="block w-full rounded border p-2" name="version" value="{{ old('version') }}" maxlength="32" required></label>
            <label>Номер сборки <input class="block w-full rounded border p-2" type="number" min="1" max="2100000000" name="build" value="{{ old('build') }}" required></label>
            <label>Дата релиза <input class="block w-full rounded border p-2" type="date" name="released_on" value="{{ old('released_on', today()->toDateString()) }}" required></label>
        </div>
        <label>Описание обновления <textarea class="block w-full rounded border p-2" name="notes" rows="4" maxlength="12000">{{ old('notes') }}</textarea></label>
        <label>APK до 128 МБ <input class="block" id="release-apk" type="file" accept=".apk" required></label>
        <label>Промоизображения и скриншоты <input class="block" type="file" name="images[]" multiple accept="image/jpeg,image/png,image/webp"><small>До пяти изображений, каждое до 1 МБ.</small></label>
        <p id="upload-status" role="status" aria-live="polite"></p>
        <div><button class="rounded-lg bg-blue-800 px-4 py-2 text-white disabled:opacity-50" type="submit">Сохранить черновик</button></div>
        <noscript>Для загрузки APK нужен JavaScript.</noscript>
    </form>
    @forelse($releases as $release)
        <article class="space-y-2 rounded-xl bg-white p-5 shadow-sm">
            <h2 class="text-lg font-semibold">{{ $release->version }} · сборка {{ $release->build }}</h2>
            <p>{{ $release->released_on->format('d.m.Y') }} · {{ number_format($release->bytes / 1048576, 2, ',', ' ') }} МБ</p>
            <p class="break-all text-sm">SHA-256 {{ $release->sha256 }}</p>
            <a class="inline-block underline" href="{{ route('academy.releases.file', $release) }}">Скачать APK для проверки</a>
            <form class="flex flex-wrap gap-2" action="{{ route('academy.releases.status', $release) }}" method="POST">
                @csrf
                @foreach(['draft' => 'Черновик', 'published' => 'Опубликован', 'archived' => 'Архив'] as $value => $label)
                    <button class="rounded border px-3 py-1 disabled:bg-gray-100" name="status" value="{{ $value }}" @disabled($release->status === $value)>{{ $label }}</button>
                @endforeach
            </form>
        </article>
    @empty
        <p>Релизов пока нет.</p>
    @endforelse
    {{ $releases->links() }}
</main>
<script>
    const form = document.querySelector('#new-release');
    const status = document.querySelector('#upload-status');
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const file = document.querySelector('#release-apk').files[0];
        const button = form.querySelector('button[type="submit"]');
        if (!file || file.size < 1 || file.size > 128 * 1024 * 1024) {
            status.textContent = 'Выберите APK размером до 128 МБ.';
            return;
        }

        button.disabled = true;
        const csrf = document.querySelector('meta[name="csrf-token"]').content;
        const send = async (url, body, type) => {
            const response = await fetch(url, {
                method: 'POST',
                headers: {'Content-Type': type, 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json'},
                body,
            });
            if (!response.ok || response.status !== 204) throw new Error(String(response.status));
        };

        try {
            const beginUrl = @json(route('academy.releases.begin', [], false));
            const chunkUrl = @json(route('academy.releases.chunk', ['offset' => 0], false));
            await send(beginUrl, JSON.stringify({bytes: file.size}), 'application/json');
            const chunkSize = 1024 * 1024;
            for (let offset = 0; offset < file.size; offset += chunkSize) {
                const end = Math.min(file.size, offset + chunkSize);
                await send(chunkUrl.slice(0, -1) + offset, file.slice(offset, end), 'application/octet-stream');
                status.textContent = 'Загрузка APK: ' + Math.floor(100 * end / file.size) + '%';
            }
            status.textContent = 'Проверка APK и сохранение черновика…';
            form.submit();
        } catch (error) {
            status.textContent = 'Загрузку прервал сервер или сеть. Попробуйте ещё раз.';
            button.disabled = false;
        }
    });
</script>
</body>
</html>
