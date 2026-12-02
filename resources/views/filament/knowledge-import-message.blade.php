<div class="space-y-4">
    <div class="text-sm text-gray-500">{{ $record->source_date }}</div>
    <div class="whitespace-pre-wrap break-words text-sm">{{ $record->text !== '' ? $record->text : 'Без текста' }}</div>
    @if (count($record->media))
        <div class="space-y-2 border-t border-gray-200 pt-4 dark:border-gray-700">
            <h3 class="font-medium">Вложения оригинала</h3>
            @foreach ($record->media as $media)
                <div class="break-words text-sm">
                    {{ $media['entry'] ?? ($media['note'] ?? 'Вложение без файла') }}
                    <span class="text-gray-500"> — {{ $media['available'] ? 'В архиве' : 'Отсутствует в экспорте' }}</span>
                </div>
            @endforeach
        </div>
    @endif
</div>
