<?php

namespace App\Services;

use App\Models\Coaching;
use App\Models\ControlResponse;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class EmployeeDossier
{
    public const NOTE_TYPES = [
        'note' => 'Наблюдение',
        'first_impression' => 'Первое впечатление',
        'incident' => 'Рабочий инцидент',
        'achievement' => 'Достижение',
    ];

    public static function canView(?User $actor, ?User $employee): bool
    {
        return $actor !== null && $employee !== null
            && $actor->isApproved() && $employee->isApproved()
            && (int) $actor->id !== (int) $employee->id
            && app(RolePreviewContext::class)->displayRole() === null
            && (($actor->isAdmin() && in_array($employee->role, ['cleaner', 'supervisor'], true))
                || ($actor->role === 'supervisor' && $employee->role === 'cleaner'));
    }

    public function authorize(User $employee): User
    {
        $actor = auth()->user();
        abort_unless(self::canView($actor, $employee), 403);

        return $actor;
    }

    public static function restrictDates($query, User $actor, string $employeeColumn, string $date)
    {
        if (!$actor->isAdmin() && \Illuminate\Support\Facades\Schema::hasTable('private_staff_periods')) {
            $query->whereNotExists(fn($q)=>$q->selectRaw('1')->from('private_staff_periods as periods')
                ->whereColumn('periods.employee_id',$employeeColumn)
                ->whereRaw("CAST(periods.starts AS TEXT) <= substr(CAST($date AS TEXT),1,10)")
                ->whereRaw("(periods.ends IS NULL OR CAST(periods.ends AS TEXT) >= substr(CAST($date AS TEXT),1,10))"));
        }
        return $query;
    }

    public function visibleRecords(User $employee)
    {
        $actor = $this->authorize($employee);
        $query = DB::table('employee_dossier_records as records')->where('records.employee_id',$employee->id);
        if (!$actor->isAdmin() && \Illuminate\Support\Facades\Schema::hasColumn('employee_dossier_records','private_role')) {
            $query->where(function ($q) use ($actor) {
                $q->where('records.private_role',false)->orWhere(function ($legacy) use ($actor) {
                    $legacy->whereNull('records.private_role');
                    self::restrictDates($legacy,$actor,'records.employee_id','records.created_at');
                });
            });
        }
        return $query;
    }

    private function records(User $employee)
    {
        return $this->visibleRecords($employee)
            ->leftJoin('users as authors', 'authors.id', '=', 'records.author_id')
            ->where('records.employee_id', $employee->id)
            ->select('records.*', 'authors.name as author_name');
    }

    public function add(User $employee, string $kind, string $body, array $photos = []): void
    {
        $actor = $this->authorize($employee);
        abort_unless(in_array($kind, ['portrait', 'attention', ...array_keys(self::NOTE_TYPES)], true), 422);
        $body = trim($body);
        abort_unless($body !== '' && mb_strlen($body) <= 4000, 422);

        abort_unless($photos === [] || isset(self::NOTE_TYPES[$kind]), 422);
        Validator::make(['dossierPhotos' => $photos], [
            'dossierPhotos' => ['array', 'max:5'],
            'dossierPhotos.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120',
                'dimensions:max_width=8192,max_height=8192'],
        ])->validate();

        $paths = [];
        try {
            foreach ($photos as $photo) {
                $path = $photo->store('employee-dossier/'.$employee->id, 'local');
                if (! $path) {
                    throw ValidationException::withMessages(['dossierPhotos' => 'Не удалось сохранить фото. Попробуйте ещё раз.']);
                }
                $paths[] = $path;
            }
            DB::transaction(function () use ($employee, $actor, $kind, $body, $paths): void {
                $id = DB::table('employee_dossier_records')->insertGetId([
                    'employee_id' => $employee->id,
                    ...(\Illuminate\Support\Facades\Schema::hasColumn('employee_dossier_records','private_role')
                        ? ['private_role'=>$employee->role !== 'cleaner'] : []),
                    'author_id' => $actor->id,
                    'kind' => $kind,
                    'body' => $body,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                foreach ($paths as $path) {
                    DB::table('employee_dossier_photos')->insert(['record_id' => $id, 'path' => $path]);
                }
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($paths);
            throw $e;
        }
    }

    public function closeAttention(User $employee, int $record): void
    {
        $actor = $this->authorize($employee);
        $updated = DB::table('employee_dossier_records')->where('employee_id', $employee->id)
            ->whereIn('id',$this->visibleRecords($employee)->select('records.id'))->where('id', $record)->where('kind', 'attention')->whereNull('closed_at')
            ->update(['closed_at' => now(), 'closed_by' => $actor->id, 'updated_at' => now()]);
        abort_unless($updated === 1, 404);
    }

    public function summary(User $employee): array
    {
        $this->authorize($employee);

        return [
            'portrait' => $this->records($employee)->where('kind', 'portrait')->latest('records.id')->first(),
            'attention' => $this->records($employee)->where('kind', 'attention')->whereNull('closed_at')
                ->orderByDesc('records.id')->get(),
        ];
    }

    public function history(User $employee, string $filter, int $limit): Collection
    {
        $this->authorize($employee);
        $limit = max(1, min($limit, 1000));
        $items = collect();

        if (in_array($filter, ['all', 'notes'], true)) {
            $manual = $this->records($employee)->whereIn('kind', array_keys(self::NOTE_TYPES))
                ->latest('records.created_at')->orderByDesc('records.id')->limit($limit)->get();
            $photos = DB::table('employee_dossier_photos')->whereIn('record_id', $manual->pluck('id'))
                ->orderBy('id')->get(['id', 'record_id'])->groupBy('record_id');
            foreach ($manual as $record) {
                $items->push($this->event('manual-'.$record->id, self::NOTE_TYPES[$record->kind],
                    $record->body, $record->created_at, $record->author_name, photos: $photos->get($record->id, collect())
                        ->map(fn ($photo) => route('page-users.dossier.photo', ['employee' => $employee->id, 'photo' => $photo->id]))->all()));
            }
        }

        if (in_array($filter, ['all', 'quality'], true)) {
            // A promotion must not hide inspections received while the employee was a cleaner.
            // Checks authored by a supervisor are not assessments of that supervisor.
            if (\Illuminate\Support\Facades\Schema::hasTable('tea_meetings')) {
                $meetings = self::restrictDates(\App\Models\TeaMeeting::query(),auth()->user(),'tea_meetings.employee_id','tea_meetings.held_on')
                    ->with('supervisor')->where('employee_id',$employee->id)->whereNotNull('submitted_at')
                    ->latest('held_on')->latest('id')->limit($limit)->get();
                foreach ($meetings as $meeting) {
                    $items->push($this->event('tea-'.$meeting->id,'Чаепитие',$meeting->category,$meeting->held_on,
                        $meeting->supervisor?->name,'tea',route('tea.show',$meeting)));
                }
            }
            $controls = self::restrictDates(ControlResponse::query(),auth()->user(),'control_responses.cleaner_id','COALESCE(inspection_date,cleaning_date,sent_at,created_at)')->with(['apartment', 'supervisor'])
                ->where('cleaner_id', $employee->id)->where('status', ControlResponse::STATUS_SENT)
                ->orderByRaw("COALESCE(NULLIF(CAST(inspection_date AS TEXT), ''), NULLIF(CAST(cleaning_date AS TEXT), ''), NULLIF(CAST(sent_at AS TEXT), ''), CAST(created_at AS TEXT)) DESC")
                ->orderByDesc('id')->limit($limit)->get();
            foreach ($controls as $record) {
                $items->push($this->event('control-'.$record->id, 'Контроль',
                    ($record->apartment?->name ?? 'Квартира не указана').' · '.$record->result_zone_label,
                    $record->inspection_date ?? $record->cleaning_date ?? $record->sent_at ?? $record->created_at,
                    $record->supervisor?->name, 'control', route('page-profile.checks.result', $record), $record->result_zone));
            }

            $coachings = self::restrictDates(Coaching::query(),auth()->user(),'coachings.user_id','COALESCE(inspection_date,created_at)')->with(['apartment', 'supervisor'])
                ->where('user_id', $employee->id)->where('status', 'sent')
                ->orderByRaw("COALESCE(NULLIF(CAST(inspection_date AS TEXT), ''), CAST(created_at AS TEXT)) DESC")
                ->orderByDesc('id')->limit($limit)->get();
            foreach ($coachings as $record) {
                $items->push($this->event('coaching-'.$record->id, 'Коучинг',
                    $record->reason ?: ($record->apartment?->name ?? ''),
                    $record->inspection_date ?? $record->created_at, $record->supervisor?->name,
                    'coaching', route('page-coachings.show', $record)));
            }
        }

        if (in_array($filter, ['all', 'events'], true)) {
            if ($employee->work_started_at) {
                $items->push($this->event('work-start', 'Начало работы', '', $employee->work_started_at, null, 'event'));
            }
            $records = $this->records($employee)->whereIn('kind', ['attention', 'portrait'])
                ->latest('records.created_at')->orderByDesc('records.id')->limit($limit)->get();
            foreach ($records as $record) {
                $items->push($this->event('event-'.$record->id,
                    $record->kind === 'portrait' ? 'Портрет обновлён' : 'Точка внимания добавлена',
                    $record->body, $record->created_at, $record->author_name, 'event'));
            }
            $closed = $this->records($employee)->leftJoin('users as closers', 'closers.id', '=', 'records.closed_by')
                ->addSelect('closers.name as closer_name')->where('kind', 'attention')->whereNotNull('closed_at')
                ->orderByDesc('closed_at')->orderByDesc('records.id')->limit($limit)->get();
            foreach ($closed as $record) {
                $items->push($this->event('closed-'.$record->id, 'Точка внимания закрыта',
                    $record->body, $record->closed_at, $record->closer_name, 'event', null, 'green'));
            }
        }

        return $items->filter()->sortByDesc(fn (array $item) => $item['date']->getTimestamp())->take($limit)->values();
    }

    private function event(string $key, string $title, string $body, mixed $date, ?string $author,
        string $type = 'note', ?string $url = null, ?string $tone = null, array $photos = []): ?array
    {
        if (! $date) {
            return null;
        }

        return compact('key', 'title', 'body', 'author', 'type', 'url', 'tone', 'photos')
            + ['date' => Carbon::parse($date, 'Europe/Rome')->locale('ru')];
    }
}
