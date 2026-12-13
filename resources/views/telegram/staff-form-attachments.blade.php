@php
    $kind = match (true) {
        $question instanceof \App\Models\SalaryQuestion => 'salary',
        $question instanceof \App\Models\ScheduleQuestion => 'schedule',
        default => 'feedback',
    };
@endphp
@if (! empty($question->attachments))
    <div style="margin: 10px 0; overflow-wrap: anywhere">
        <strong>📎 Вложения ({{ count($question->attachments) }})</strong>
        @foreach ($question->attachments as $index => $file)
            <div style="margin: 6px 0">
                <a href="{{ route('staff-form.attachment', [$kind, $question->id, $index]) }}" download>{{ $file['name'] ?? 'Файл '.($loop->iteration) }}</a>
            </div>
        @endforeach
    </div>
@endif
