@php
    $user = $getRecord();
    $fields = \App\Filament\Resources\Users\Support\UserCardFields::normalize($getLivewire()->cardFields);
    $role = match ($user->role) {
        'admin' => 'Администратор', 'supervisor' => 'Супервайзер', 'cleaner' => 'Клинер', default => '—',
    };
@endphp
<div class="space-y-1 px-1 py-1">
    @if (in_array('avatar', $fields, true) && $user->avatar_url)
        <img src="{{ $user->avatar_url }}" alt="" loading="lazy" class="mb-2 h-10 w-10 rounded-full object-cover">
    @endif
    <div class="break-words text-base font-semibold text-gray-950 dark:text-white">{{ $user->name }}</div>
    @if (in_array('role', $fields, true))
        <div class="text-sm text-gray-600 dark:text-gray-400">{{ $role }}</div>
    @endif
    @foreach ($fields as $field)
        @php
            $line = match ($field) {
                'birthday' => ['ДР', $user->birthday?->translatedFormat('j F') ?? '—'],
                'anniversary' => ['Годовщина', $user->work_started_at?->translatedFormat('j F') ?? '—'],
                'started' => ['Работает с', $user->work_started_at?->format('d.m.Y')],
                'active' => ['Активность', $user->is_active ? 'Активен' : 'Неактивен'],
                'status' => ['Доступ', match ($user->status) { 'approved' => 'Одобрен', 'pending' => 'Ожидает', 'rejected' => 'Отклонён', default => '—' }],
                'dip' => ['DIP', $user->dip ? 'Да' : 'Нет'],
                'telegram' => ['Telegram', filled($user->telegram_username) ? '@'.ltrim($user->telegram_username, '@') : null],
                'email' => ['Email', $user->email],
                'last_login' => ['Последний вход', $user->last_login_at?->format('d.m.Y H:i')],
                default => null,
            };
        @endphp
        @if ($line && filled($line[1]))
            <div class="break-words text-sm text-gray-600 dark:text-gray-400">{{ $line[0] }} · <span class="text-gray-900 dark:text-gray-200">{{ $line[1] }}</span></div>
        @endif
    @endforeach
</div>
