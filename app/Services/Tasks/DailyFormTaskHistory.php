<?php

namespace App\Services\Tasks;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Remember actual assignment windows so history is not reconstructed from today's settings. */
final class DailyFormTaskHistory
{
    public static function contains(User $user, string $kind, string $date): bool
    {
        return Schema::hasTable('daily_form_task_occurrences') && DB::table('daily_form_task_occurrences')
            ->where(['user_id' => $user->id, 'kind' => $kind, 'form_date' => $date])->exists();
    }

    public static function capture(CarbonImmutable $now): void
    {
        if (! Schema::hasTable('daily_form_task_occurrences')) {
            return;
        }
        $local = $now->setTimezone('Europe/Rome');
        $today = $local->toDateString();
        foreach ([
            DailyTaskSettings::PLAN => [$today, $local->addDay()->toDateString()],
            DailyTaskSettings::CLOSE => [$local->subDay()->toDateString(), $today],
        ] as $kind => $dates) {
            if (! Schema::hasTable($kind === DailyTaskSettings::PLAN ? 'shift_plans' : 'shift_close_reports')) {
                continue;
            }
            $settings = DailyTaskSettings::get($kind);
            if (! $settings['enabled']) {
                continue;
            }
            $open = array_filter($dates, fn ($date) =>
                $local->gte(DailyFormTaskWindow::opensAt($kind, $date, $settings['start_time']))
                && $local->lt(DailyFormTaskWindow::expiresAt($kind, $date)));
            if ($open === []) {
                continue;
            }
            $users = User::query()->activeStaff()->whereIn('role', DailyTaskSettings::roles($kind));
            if ($kind !== DailyTaskSettings::PLAN || $settings['configured']) {
                $users->whereIn('id', $settings['assignee_ids']);
            }
            $rows = [];
            foreach ($users->pluck('id') as $id) {
                foreach ($open as $date) {
                    $rows[] = ['user_id' => $id, 'kind' => $kind, 'form_date' => $date, 'opened_at' => $local];
                }
            }
            if ($rows !== []) {
                DB::table('daily_form_task_occurrences')->insertOrIgnore($rows);
            }
        }
    }
}
