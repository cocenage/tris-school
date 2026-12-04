<?php

namespace App\Services\Analytics;

use App\Services\AcademySearch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

final class SearchAnalytics
{
    public const GROUPS = [
        'pages' => 'Разделы', 'actions' => 'Действия', 'admin' => 'Администрирование',
        'apartments' => 'Квартиры', 'users' => 'Пользователи', 'quality' => 'Отдел качества',
        'instructions' => 'Инструкции', 'wiki' => 'Информация о квартирах',
        'requests' => 'Заявки', 'controls' => 'Контроли', 'attachments' => 'Вложения',
        'tasks' => 'Задачи', 'knowledge' => 'Справочник', 'inventory' => 'Инвентарь',
    ];

    /** Do not retain obvious contact details, identifiers, URLs or credential-like text. */
    public static function queryLabel(string $query): ?string
    {
        $query = AcademySearch::normalize($query);
        $query = preg_replace('/\s+/u', ' ', $query) ?? '';
        if (mb_strlen($query) < 3 || mb_strlen($query) > 120
            || preg_match('/[\p{N}@#\/\\\\]|www\.|парол|password|passcode|token|токен|пин-код|секрет|код доступа|ключ доступа|login|логин/iu', $query)) {
            return null;
        }

        return $query;
    }

    public static function metrics(string $query, string $role, array $response, int $durationMs): array
    {
        $failed = (bool) ($response['failed'] ?? false);
        $groups = $failed ? [] : ($response['groups'] ?? []);
        $count = array_sum(array_map(fn ($group) => max(0, (int) ($group['total'] ?? 0)), $groups));
        $top = array_key_first($groups);

        return [
            'query' => self::queryLabel($query),
            'role' => in_array($role, ['cleaner', 'supervisor', 'admin'], true) ? $role : 'other',
            'outcome' => $failed ? 'error' : ($count > 0 ? 'found' : 'empty'),
            'duration_ms' => max(0, min(600000, $durationMs)),
            'result_count' => min(2147483647, $count),
            'top_group' => isset(self::GROUPS[$top]) ? $top : null,
        ];
    }

    public function record(array $metrics): void
    {
        try {
            if (!Schema::connection('analytics')->hasTable('academy_search_events')) {
                return;
            }
            DB::connection('analytics')->table('academy_search_events')->insert($metrics + ['created_at' => now()]);
        } catch (\Throwable $exception) {
            // Search must remain usable when the independent analytics database is unavailable.
            Log::warning('Search analytics write unavailable', ['exception_type' => $exception::class]);
        }
    }

    public function summarize(int $days = 30): array
    {
        $days = in_array($days, [7, 30, 90], true) ? $days : 30;
        $empty = [
            'available' => false, 'total' => 0, 'found' => 0, 'empty' => 0, 'errors' => 0,
            'empty_rate' => null, 'average_ms' => null, 'popular' => [], 'missing' => [], 'groups' => [], 'roles' => [],
        ];

        try {
            if (!Schema::connection('analytics')->hasTable('academy_search_events')) {
                return $empty;
            }
            $base = DB::connection('analytics')->table('academy_search_events')
                ->where('created_at', '>=', now()->subDays($days - 1)->startOfDay());
            $outcomes = (clone $base)->select('outcome')->selectRaw('COUNT(*) AS total')->groupBy('outcome')->pluck('total', 'outcome');
            $found = (int) $outcomes->get('found', 0);
            $missing = (int) $outcomes->get('empty', 0);
            $errors = (int) $outcomes->get('error', 0);
            $valid = $found + $missing;
            $average = (clone $base)->whereIn('outcome', ['found', 'empty'])->avg('duration_ms');
            $queries = (clone $base)->whereNotNull('query')->whereIn('outcome', ['found', 'empty']);
            $topQueries = fn ($query) => $query->select('query')->selectRaw('COUNT(*) AS total')
                ->groupBy('query')->orderByDesc('total')->orderBy('query')->limit(20)->get()->map(fn ($row) => [
                    'label' => $row->query, 'total' => (int) $row->total,
                ])->all();
            $groups = (clone $base)->where('outcome', 'found')->whereNotNull('top_group')
                ->select('top_group')->selectRaw('COUNT(*) AS total')->groupBy('top_group')->orderByDesc('total')->get()
                ->map(fn ($row) => ['label' => self::GROUPS[$row->top_group] ?? $row->top_group, 'total' => (int) $row->total])->all();
            $roles = (clone $base)->select('role')->selectRaw('COUNT(*) AS total')->groupBy('role')->orderByDesc('total')->get()
                ->map(fn ($row) => ['label' => ['cleaner'=>'Клинеры', 'supervisor'=>'Супервайзеры', 'admin'=>'Администраторы'][$row->role] ?? 'Другие', 'total' => (int) $row->total])->all();

            return [
                'available' => true, 'total' => $valid + $errors, 'found' => $found, 'empty' => $missing, 'errors' => $errors,
                'empty_rate' => $valid > 0 ? round(100 * $missing / $valid, 1) : null,
                'average_ms' => $average === null ? null : (int) round($average),
                'popular' => $topQueries(clone $queries), 'missing' => $topQueries((clone $queries)->where('outcome', 'empty')),
                'groups' => $groups, 'roles' => $roles,
            ];
        } catch (\Throwable $exception) {
            Log::warning('Search analytics read unavailable', ['exception_type' => $exception::class]);
            return $empty;
        }
    }

    public function prune(): void
    {
        if (Schema::connection('analytics')->hasTable('academy_search_events')) {
            DB::connection('analytics')->table('academy_search_events')->where('created_at', '<', now()->subDays(90))->delete();
        }
    }
}
