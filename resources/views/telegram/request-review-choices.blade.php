<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>Рассмотрение заявки · TRIS Academy</title>
    <script src="https://telegram.org/js/telegram-web-app.js"></script>
    <style>
        :root {color-scheme:light dark;font:16px/1.45 system-ui,sans-serif}
        *{box-sizing:border-box}body{margin:0;background:var(--tg-theme-bg-color,Canvas);color:var(--tg-theme-text-color,CanvasText)}
        main{max-width:34rem;margin:auto;padding:20px 18px max(24px,env(safe-area-inset-bottom))}
        h1{font-size:22px;line-height:1.3;margin:0 0 4px}.hint{color:var(--tg-theme-hint-color,GrayText);font-size:13px}
        .card{padding:14px;border-radius:16px;margin:16px 0;background:var(--tg-theme-secondary-bg-color,Field)}
        p{white-space:pre-wrap;overflow-wrap:anywhere;margin:8px 0}
        a{display:block;min-height:48px;padding:13px 16px;margin:8px 0;border-radius:14px;text-decoration:none;font-weight:600;color:var(--tg-theme-text-color,CanvasText);background:var(--tg-theme-secondary-bg-color,Field)}
        a:focus-visible,button:focus-visible{outline:2px solid #3678b1;outline-offset:3px}
        button{font:inherit;width:100%;min-height:46px;margin:10px 0;border:0;border-radius:14px;background:transparent;color:var(--tg-theme-hint-color,GrayText)}
    </style>
</head>
<body>
<main>
    <h1>Рассмотрение заявки</h1>
    <div class="hint">{{ $requestLabel }} · #{{ $question->id }}</div>
    <div class="card">
        <strong>{{ $employeeName }}</strong>
        <p class="hint">{{ $question->type }}</p>
        <p>{{ $question->comment }}</p>
        @include('telegram.staff-form-attachments', ['question' => $question])
        @if($question->status === 'in_progress')
            <p class="hint">В работе · {{ $question->reviewer?->name ?: 'Ответственный руководитель' }}</p>
            <p>{{ $question->admin_comment }}</p>
        @endif
    </div>
    <a href="{{ $actions['approve'] }}">Решить вопрос</a>
    <a href="{{ $actions['work'] }}">{{ $question->status === 'in_progress' ? 'Обновить ход работы' : 'Взять в работу' }}</a>
    <a href="{{ $actions['reject'] }}">Отказать</a>
    <button id="cancel" type="button">Отмена</button>
</main>
<script>
    const app = window.Telegram?.WebApp;
    app?.ready();
    document.getElementById('cancel').addEventListener('click', () => app?.initData ? app.close() : history.back());
</script>
</body>
</html>
