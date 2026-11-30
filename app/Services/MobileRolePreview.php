<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Str;

final class MobileRolePreview
{
    public const REQUEST_ROLE = 'tris_interactive_preview_role';

    public static function available(): bool
    {
        $database = config('database.connections.sqlite.database');
        $expected = realpath(storage_path('app/mobile-dev/primary.sqlite'));

        return app()->environment('mobiledev')
            && config('app.url') === 'http://127.0.0.1:8765'
            && config('database.default') === 'sqlite'
            && is_string($database) && $expected !== false && realpath($database) === $expected
            && ! config('database.connections.sqlite.url')
            && config('queue.default') === 'sync'
            && ! config('services.telegram.bot_token')
            && ! config('services.telegram.scheduled_bot_token')
            && ! config('services.telegram.admin_chat_id');
    }

    public function account(string $role): User
    {
        abort_unless(self::available() && in_array($role, ['cleaner', 'supervisor'], true), 403);
        $email = 'mobile-preview-'.$role.'@example.invalid';
        $account = User::query()->where('email', $email)->first();
        if ($account) {
            // Never impersonate a real or repurposed account.
            abort_unless($account->role === $role && $account->isApproved() && ! $account->telegram_id, 403);
            return $account;
        }

        $account = new User;
        $account->forceFill([
            'name' => $role === 'cleaner' ? 'Тестовый клинер' : 'Тестовый супервайзер',
            'email' => $email,
            'password' => Str::random(64),
            'role' => $role,
            'status' => 'approved',
            'is_active' => true,
            'birthday' => '1990-01-01',
            'work_started_at' => now()->subMonths(6)->toDateString(),
            'email_verified_at' => now(),
        ])->save();

        return $account;
    }
}
