<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Вложения · TRIS Academy</title>
    <style>
        :root{font:16px/1.5 system-ui;color-scheme:light dark}
        body{margin:0;background:Canvas;color:CanvasText}main{max-width:42rem;margin:auto;padding:20px}
        section{border:1px solid GrayText;border-radius:16px;padding:16px;margin:16px 0}
        label{display:block;margin:10px 0}textarea{width:100%;box-sizing:border-box;font:inherit}
        button{font:inherit;padding:12px 18px;border-radius:12px;cursor:pointer}a{overflow-wrap:anywhere}
        small{color:GrayText}ul{padding-left:20px}
    </style>
</head>
<body><main>
    <a href="{{ $back }}">← Назад к заявке</a>
    <h1>Управление вложениями</h1>
    <p>{{ $record->user?->name }} · {{ $record->type }}</p>
    <section>
        <strong>Telegram: {{ ['pending'=>'Синхронизация','synced'=>'Синхронизировано','attention'=>'Требуется проверка'][$sync->state] ?? $sync->state }}</strong>
        @if($sync->last_error)
            <p>{{ [
                'source_unconfirmed'=>'Исходная карточка не подтверждена.',
                'destination_changed'=>'Изменился чат или тема. Автоматическая отправка остановлена.',
                'card_edit_failed'=>'Не удалось обновить карточку.',
                'file_missing'=>'Файл не найден в хранилище.',
                'upload_unconfirmed'=>'Отправка файла не подтверждена. Повтор вслепую запрещён.',
                'removed_upload_unconfirmed'=>'У удалённого файла нет подтверждённого ID сообщения.',
                'delete_failed'=>'Удаление файла не подтверждено.',
                'delete_refused'=>'Telegram не разрешил удалить старый файл.',
                'invalid_attachment_receipt'=>'ID файла совпадает с исходной карточкой. Удаление остановлено.',
                'uploads_pending'=>'Ожидается отправка файлов.',
                'request_missing'=>'Заявка не найдена.',
            ][$sync->last_error] ?? 'Необходима проверка доставки.' }}</p>
        @endif
        <small>Удаление из Academy не гарантирует удаление старого сообщения в Telegram. Оригиналы сохраняются в истории.</small>
        @if($sync->state === 'attention')
            <form method="post" action="{{ route('staff-form.attachments.retry', [$kind, $record->id]) }}">
                @csrf
                <button type="submit">Повторить безопасную сверку</button>
            </form>
        @endif
    </section>
    @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
    @if($errors->any())<ul role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    <form method="post" enctype="multipart/form-data" action="{{ route('staff-form.attachments.store', [$kind, $record->id]) }}">
        @csrf
        <input type="hidden" name="hash" value="{{ $hash }}">
        <section>
            <h2>Текущие файлы</h2>
            @forelse($files as $index => $file)
                <label><input type="checkbox" name="remove[]" value="{{ $index }}"> Удалить — <a href="{{ route('staff-form.attachment', [$kind, $record->id, $index]) }}">{{ $file['name'] ?? 'Файл' }}</a></label>
            @empty<p>Нет вложений.</p>@endforelse
        </section>
        <section>
            <label for="files">Добавить файлы (до 10 МБ каждый)</label>
            <input id="files" type="file" name="files[]" multiple>
            <p><small>Чтобы заменить файл, отметьте старый для удаления и добавьте новый.</small></p>
            <label for="reason">Причина изменения *</label>
            <textarea id="reason" name="reason" rows="3" required maxlength="500">{{ old('reason') }}</textarea>
        </section>
        <button type="submit">Сохранить изменения</button>
    </form>
</main></body>
</html>
