<?php

namespace App\Services\Tasks;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class DailyTaskSettings
{
    public const PLAN = 'shift_plan';

    public const CLOSE = 'shift_close';

    public static function roles(string $kind): array
    {
        return match ($kind) {
            self::PLAN => ['admin', 'supervisor'],
            self::CLOSE => ['admin', 'supervisor'],
        };
    }

    public static function options(string $kind): array
    {
        return User::query()->activeStaff()->whereIn('role', self::roles($kind))
            ->orderBy('name')->pluck('name', 'id')->all();
    }

    public static function get(string $kind): array
    {
        $row = Schema::hasTable('daily_task_settings')
            ? DB::table('daily_task_settings')->where('kind', $kind)->first()
            : null;

        if ($row !== null) {
            return [
                'enabled' => (bool) $row->enabled,
                'assignee_ids' => array_map('intval', json_decode($row->assignee_ids, true, 512, JSON_THROW_ON_ERROR)),
                'start_time' => $row->start_time,
                'configured' => true,
            ];
        }

        return [
            'enabled' => true,
            'assignee_ids' => $kind === self::CLOSE ? array_map('intval', config('shift-close.assignee_ids', [])) : [],
            'start_time' => $kind === self::CLOSE ? config('shift-close.start_time') : null,
            'configured' => false,
        ];
    }

    public static function formData(string $kind): array
    {
        $settings = self::get($kind);
        if ($kind === self::PLAN && ! $settings['configured']) {
            $settings['assignee_ids'] = User::query()->activeStaff()->whereIn('role', self::roles(self::PLAN))->pluck('id')->map(fn ($id) => (int) $id)->all();
        }
        // Removed or deactivated users should not prevent editing the settings.
        $settings['assignee_ids'] = array_values(array_intersect($settings['assignee_ids'], array_keys(self::options($kind))));

        return $settings;
    }

    public static function assigned(string $kind, User $user): bool
    {
        if (! in_array($user->role, self::roles($kind), true) || ! $user->is_active) {
            return false;
        }
        $settings = self::get($kind);
        if (! $settings['enabled']) {
            return false;
        }
        if ($kind === self::PLAN && ! $settings['configured']) {
            return $user->canManageTasks() && $user->is_active;
        }

        return in_array((int) $user->id, $settings['assignee_ids'], true);
    }

    public static function canPlan(User $user): bool
    {
        // Preserve the administrator's existing direct management access.
        return $user->isApproved() && ($user->role === 'admin' || self::assigned(self::PLAN, $user));
    }

    public static function started(string $kind, CarbonImmutable $now): bool
    {
        $time = self::get($kind)['start_time'];

        return ! is_string($time) || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)
            || $now->setTimezone('Europe/Rome')->format('H:i') >= $time;
    }

    public static function save(User $actor, string $kind, array $input): void
    {
        abort_unless($actor->isApproved() && $actor->role === 'admin', 403);
        app(\App\Services\RolePreviewContext::class)->assertWritable();
        abort_unless(Schema::hasTable('daily_task_settings'), 503);

        $data = Validator::make($input, [
            'enabled' => ['required', 'boolean'],
            'assignee_ids' => ['present', 'array'],
            'assignee_ids.*' => ['required', 'integer', 'distinct', Rule::in(array_keys(self::options($kind)))],
            'start_time' => ['nullable', 'date_format:H:i'],
        ])->validate();

        $now = now();
        DB::table('daily_task_settings')->upsert([[
            'kind' => $kind,
            'enabled' => (bool) $data['enabled'],
            'assignee_ids' => json_encode(array_values(array_map('intval', $data['assignee_ids'])), JSON_THROW_ON_ERROR),
            'start_time' => $data['start_time'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['kind'], ['enabled', 'assignee_ids', 'start_time', 'updated_at']);
    }
}
