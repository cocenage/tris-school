<?php

namespace App\Services;

use App\Models\AntigocciaReport;
use App\Models\Coaching;
use App\Models\ControlResponse;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class UnifiedChecksHistory
{
    public function paginate(User $actor, array $filters = [], int $perPage = 20, string $pageName = 'page', ?int $pageNumber = null): LengthAwarePaginator
    {
        abort_unless($actor->isApproved() && in_array($actor->role, ['cleaner', 'supervisor', 'admin'], true), 403);

        $queries = [];
        $type = $filters['type'] ?? 'all';
        foreach ([
            'tea' => ['tea_meetings','employee_id','host_id','category','Чаепитие','CAST(r.held_on AS TEXT)'],
            'control' => ['control_responses', 'cleaner_id', 'supervisor_id', 'comment', 'Контроль', "COALESCE(NULLIF(CAST(r.inspection_date AS TEXT), ''), NULLIF(CAST(r.cleaning_date AS TEXT), ''), NULLIF(CAST(r.sent_at AS TEXT), ''), CAST(r.created_at AS TEXT))"],
            'coaching' => ['coachings', 'user_id', 'supervisor_id', 'reason', 'Коучинг', "COALESCE(NULLIF(CAST(r.inspection_date AS TEXT), ''), CAST(r.created_at AS TEXT))"],
            'anti' => ['antigoccia_reports', 'user_id', 'user_id', 'cleaner_name', 'Антикапля', "COALESCE(NULLIF(CAST(r.cleaning_date AS TEXT), ''), CAST(r.created_at AS TEXT))"],
        ] as $kind => [$table, $subject, $author, $comment, $label, $date]) {
            if ((in_array($type, ['control', 'coaching', 'anti','tea'], true) && $type !== $kind)
                || ! Schema::hasTable($table)) {
                continue;
            }
            $q = DB::table($table.' as r')
                ->leftJoin('apartments as a', 'a.id', '=', $kind === 'tea' ? DB::raw('NULL') : 'r.apartment_id')
                ->leftJoin('users as s', 's.id', '=', 'r.'.$subject)
                ->leftJoin('users as u', 'u.id', '=', 'r.'.$author)
                ->selectRaw('CAST(? AS TEXT) as item_type, r.id, '.$date.' as sort_date', [$kind]);
            if ($kind === 'tea') {
                if (!\App\Models\TeaMeeting::manager($actor) || !empty($filters['apartmentId'])) continue;
                $q->whereNotNull('r.submitted_at')->where('s.id','<>',$actor->id)
                    ->where('s.status','approved')->where('s.is_active',true)
                    ->whereIn('s.role',$actor->isAdmin() ? ['cleaner','supervisor'] : ['cleaner']);
                EmployeeDossier::restrictDates($q,$actor,'r.employee_id','r.held_on');
            }
            if (! $actor->canViewAllStaffActivity()) {
                $q->where('r.'.$subject, $actor->id);
            } elseif (ctype_digit((string) ($filters['employeeId'] ?? ''))) {
                $q->where('r.'.$subject, (int) $filters['employeeId']);
            }

            foreach (['apartmentId' => 'apartment_id', 'checkerId' => $author, 'fillerId' => $author] as $key => $column) {
                if (! ctype_digit((string) ($filters[$key] ?? ''))) {
                    continue;
                }
                if (($key === 'checkerId' && $kind === 'anti') || ($key === 'fillerId' && $kind !== 'anti')) {
                    $q->whereRaw('1 = 0');
                } else {
                    $q->where('r.'.$column, (int) $filters[$key]);
                }
            }

            if (($filters['completed'] ?? '') === '1' && !in_array($kind,['anti','tea'],true)) {
                $q->where('r.status', 'sent');
            }

            $zone = $filters['zone'] ?? 'all';
            $manager = $actor->canViewAllStaffActivity();
            if ($zone === 'red' && ! $manager) {
                $zone = 'yellow';
            }
            if (in_array($zone, ['green', 'yellow', 'red'], true)) {
                if ($kind !== 'control') {
                    $q->whereRaw('1 = 0');
                } else {
                    $q->whereIn('r.result_zone', match ($zone) {
                        'green' => ['green'],
                        'red' => ['red'],
                        default => $manager ? ['yellow'] : ['yellow', 'red'],
                    });
                }
            }

            foreach (['apartment' => ['a.name', 'a.address', 'a.code'], 'author' => ['u.name'], 'employee' => ['s.name']] as $key => $columns) {
                if ($key === 'employee' && ! $actor->canViewAllStaffActivity()) {
                    continue;
                }
                foreach ($this->terms((string) ($filters[$key] ?? '')) as $term) {
                    $this->matchTerm($q, $columns, $term);
                }
            }

            foreach ($this->terms((string) ($filters['search'] ?? '')) as $term) {
                $columns = ['a.name', 'a.address', 'a.code', 's.name', 'u.name', 'r.'.$comment, DB::raw($date)];
                $this->matchTerm($q, $columns, $term, $label);
            }

            $queries[] = $q;
        }

        if ($queries === []) {
            return new LengthAwarePaginator([], 0, max(1, min($perPage, 100)), $pageNumber ?? LengthAwarePaginator::resolveCurrentPage($pageName), [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
                'pageName' => $pageName,
            ]);
        }

        $union = array_shift($queries);
        foreach ($queries as $query) {
            $union->unionAll($query);
        }

        $query = DB::query()->fromSub($union, 'checks');
        foreach (['dateFrom' => '>=', 'dateTo' => '<='] as $key => $operator) {
            $value = $filters[$key] ?? '';
            if (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
                && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                $query->whereRaw('SUBSTR(sort_date, 1, 10) '.$operator.' ?', [$value]);
            }
        }

        $page = $query->orderByDesc('sort_date')->orderBy('item_type')->orderByDesc('id')->paginate(max(1, min($perPage, 100)), ['*'], $pageName, $pageNumber);
        $models = [];
        foreach ([
            'tea' => [\App\Models\TeaMeeting::class, ['cleaner','supervisor']],
            'control' => [ControlResponse::class, ['apartment', 'cleaner', 'supervisor']],
            'coaching' => [Coaching::class, ['apartment', 'cleaner', 'supervisor']],
            'anti' => [AntigocciaReport::class, ['apartment', 'user']],
        ] as $kind => [$class, $relations]) {
            $ids = $page->getCollection()->where('item_type', $kind)->pluck('id');
            $models[$kind] = $ids->isEmpty() ? collect() : $class::query()->with($relations)->whereIn('id', $ids)->get()->keyBy('id');
        }
        $page->setCollection($page->getCollection()->map(function ($row) use ($models) {
            $model = $models[$row->item_type]->get($row->id);
            if ($model) {
                $model->setAttribute('history_type', $row->item_type);
                $model->setAttribute('history_date', $row->sort_date ? Carbon::parse($row->sort_date) : null);
            }

            return $model;
        })->filter()->values());

        return $page;
    }

    public function filterOptions(User $actor): array
    {
        abort_unless($actor->isApproved() && in_array($actor->role, ['cleaner', 'supervisor', 'admin'], true), 403);

        $options = ['apartments' => [], 'checkers' => [], 'fillers' => [], 'employees' => []];
        foreach ([
            ['control_responses', 'cleaner_id', 'supervisor_id', 'checkers'],
            ['coachings', 'user_id', 'supervisor_id', 'checkers'],
            ['antigoccia_reports', 'user_id', 'user_id', 'fillers'],
        ] as [$table, $subject, $author, $group]) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $query = DB::table($table.' as r')
                ->leftJoin('apartments as a', 'a.id', '=', 'r.apartment_id')
                ->leftJoin('users as s', 's.id', '=', 'r.'.$subject)
                ->leftJoin('users as u', 'u.id', '=', 'r.'.$author);
            if (! $actor->canViewAllStaffActivity()) {
                $query->where('r.'.$subject, $actor->id);
            }
            $columns = [
                'apartments' => ['a.id', 'a.name'],
                $group => ['u.id', 'u.name'],
            ];
            if ($actor->canViewAllStaffActivity()) {
                $columns['employees'] = ['s.id', 's.name'];
            }
            foreach ($columns as $key => [$id, $name]) {
                foreach ((clone $query)->whereNotNull($id)->whereNotNull($name)->select($id.' as id', $name.' as name')->distinct()->get() as $row) {
                    $options[$key][$row->id] = ['id' => (string) $row->id, 'name' => (string) $row->name];
                }
            }
        }

        return array_map(fn ($items) => collect($items)->sortBy(fn ($item) => Str::lower($item['name']))->values()->all(), $options);
    }

    private function terms(string $value): array
    {
        return array_slice(preg_split('/\s+/u', Str::substr(trim($value), 0, 160), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 8);
    }

    private function matchTerm(Builder $query, array $columns, string $term, ?string $label = null): void
    {
        if ($label !== null && preg_match('/^#(\d+)$/D', $term, $m)) {
            $query->where('r.id', (int) $m[1]);

            return;
        }
        if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/D', $term, $m)) {
            $term = $m[3].'-'.$m[2].'-'.$m[1];
        }
        $variants = array_unique([$term, Str::lower($term), Str::upper($term), Str::title($term)]);
        if ($label !== null && Str::contains(Str::lower($label), Str::lower($term))) {
            return;
        }
        $query->where(function (Builder $q) use ($columns, $variants, $label, $term): void {
            foreach ($variants as $variant) {
                foreach ($columns as $column) {
                    $q->orWhereLike($column, '%'.$variant.'%');
                }
            }
            if ($label !== null && ctype_digit($term)) {
                $q->orWhere('r.id', (int) $term);
            }
        });
    }
}
