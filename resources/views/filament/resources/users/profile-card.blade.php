@php
    $user = $getRecord();
    $role = match ($user->role) {
        'admin' => 'Администратор',
        'supervisor' => 'Супервайзер',
        'cleaner' => 'Клинер',
        default => 'Не указана',
    };
    $birthday = $user->birthday?->translatedFormat('j F');
    $started = $user->work_started_at;
    $anniversary = $started?->translatedFormat('j F');
@endphp
<a href="{{ \App\Filament\Resources\Users\UserResource::getUrl('view', ['record' => $user]) }}"
   class="block space-y-3 rounded-xl border border-gray-200 p-3 dark:border-gray-700">
    <div class="flex items-center gap-3">
        <img src="{{ $user->avatar_url ?: asset('images/avatar-placeholder.png') }}" alt="" class="h-11 w-11 shrink-0 rounded-full object-cover">
        <div class="min-w-0">
            <div class="break-words font-semibold text-gray-950 dark:text-white">{{ $user->name }}</div>
            <div class="text-sm text-gray-600 dark:text-gray-400">{{ $role }} · {{ $user->is_active ? 'Активен' : 'Неактивен' }}</div>
        </div>
    </div>
    <div class="grid grid-cols-2 gap-2 text-sm">
        <div class="rounded-lg bg-gray-50 p-2 dark:bg-gray-800">
            <div class="text-xs text-gray-500">День рождения</div>
            <div class="font-medium">{{ $birthday ?? 'Не указан' }}</div>
        </div>
        <div class="rounded-lg bg-gray-50 p-2 dark:bg-gray-800">
            <div class="text-xs text-gray-500">Годовщина работы</div>
            <div class="font-medium">{{ $anniversary ?? 'Не указана' }}</div>
            @if ($started)<div class="text-xs text-gray-500">С {{ $started->format('d.m.Y') }}</div>@endif
        </div>
    </div>
    <div class="flex flex-wrap gap-2 text-xs">
        <span class="rounded-full bg-gray-100 px-2 py-1 dark:bg-gray-800">{{ match ($user->status) { 'approved' => 'Доступ одобрен', 'pending' => 'Ожидает доступа', 'rejected' => 'Доступ отклонён', default => 'Доступ неизвестен' } }}</span>
        <span class="rounded-full bg-gray-100 px-2 py-1 dark:bg-gray-800">{{ $user->dip ? 'DIP' : 'NO DIP' }}</span>
        @if (filled($user->tris_id))<span class="rounded-full bg-gray-100 px-2 py-1 dark:bg-gray-800">TRIS ID {{ $user->tris_id }}</span>@endif
    </div>
    <div class="break-all text-sm text-gray-600 dark:text-gray-400">{{ filled($user->telegram_username) ? '@'.ltrim($user->telegram_username, '@') : 'Telegram не указан' }}</div>
</a>
