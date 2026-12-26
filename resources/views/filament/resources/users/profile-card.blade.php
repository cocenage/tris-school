@php
    $user = $getRecord();
    $fields = \App\Filament\Resources\Users\Support\UserCardFields::normalize($getLivewire()->cardFields);
    $role = match ($user->role) {
        'admin' => 'Администратор', 'supervisor' => 'Супервайзер', 'cleaner' => 'Клинер', default => 'Сотрудник',
    };
    $initials = collect(preg_split('/\s+/u', trim((string) $user->name)) ?: [])
        ->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->join('');
    $lines = [];
    foreach ($fields as $field) {
        $line = match ($field) {
            'birthday' => ['День рождения', $user->birthday?->locale('ru')->translatedFormat('j F') ?? '—'],
            'anniversary' => ['Годовщина', $user->work_started_at?->locale('ru')->translatedFormat('j F') ?? '—'],
            'started' => ['Работает с', $user->work_started_at?->format('d.m.Y')],
            'active' => ['Активность', $user->is_active ? 'Активен' : 'Неактивен'],
            'status' => ['Доступ', match ($user->status) { 'approved' => 'Одобрен', 'pending' => 'Ожидает', 'rejected' => 'Отклонён', default => '—' }],
            'dip' => ['DIP', $user->dip ? 'Да' : 'Нет'],
            'telegram' => ['Telegram', filled($user->telegram_username) ? '@'.ltrim($user->telegram_username, '@') : null],
            'email' => ['Email', $user->email],
            'last_login' => ['Последний вход', $user->last_login_at?->format('d.m.Y H:i')],
            default => null,
        };
        if ($line && filled($line[1])) $lines[$field] = $line;
    }
@endphp
<div @class(['tris-person-card', 'is-admin' => $user->role === 'admin', 'is-supervisor' => $user->role === 'supervisor', 'is-cleaner' => $user->role === 'cleaner'])>
    <div class="tris-person-card__identity">
        <div class="tris-person-card__avatar" aria-hidden="true">
            @if (in_array('avatar', $fields, true) && $user->avatar_url)
                <img src="{{ $user->avatar_url }}" alt="" loading="lazy">
            @else
                {{ $initials ?: '·' }}
            @endif
        </div>
        <div class="tris-person-card__name">
            <strong>{{ $user->name }}</strong>
            @if (in_array('role', $fields, true))<span>{{ $role }}</span>@endif
        </div>
    </div>
    @if ($lines)
        <div class="tris-person-card__details">
            @foreach ($lines as $key => [$label, $value])
                <div @class(['tris-person-card__field', 'is-date' => in_array($key, ['birthday', 'anniversary'], true)])>
                    <span>{{ $label }}</span><strong>{{ $value }}</strong>
                </div>
            @endforeach
        </div>
    @endif
</div>
