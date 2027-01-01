<?php

namespace App\Services\Forms;

use App\Jobs\NotifyRequestWorkflow;
use App\Models\RequestWorkflow;
use App\Models\User;
use App\Services\Calendar\EmployeeWorkCalendarService;
use App\Services\RolePreviewContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class RequestWorkflowService
{
    public static function available(): bool
    {
        return Schema::hasTable('request_workflows') && Schema::hasTable('request_workflow_settings') && Schema::hasTable('request_workflow_events');
    }

    public function find(string $kind, int $id): Model
    {
        abort_unless(isset(RequestLifecycle::TYPES[$kind]), 404);
        return RequestLifecycle::TYPES[$kind][0]::query()->findOrFail($id);
    }

    public function eligible(string $kind, ?User $actor): bool
    {
        return isset(RequestLifecycle::TYPES[$kind]) && $actor && $actor->isApproved()
            && in_array($actor->role, ['admin', 'supervisor'], true);
    }

    public function canView(RequestWorkflow $flow, User $actor): bool
    {
        return $actor->isApproved() && !app(RolePreviewContext::class)->isActive()
            && ((int) $flow->employee_id === (int) $actor->id
                || ($this->eligible($flow->kind, $actor) && ($actor->isAdmin()
                    || (int) $flow->responsible_id === (int) $actor->id || $this->canCover($flow, $actor))));
    }

    public function staffQueue(User $actor): Builder
    {
        $query = RequestWorkflow::query();
        if (!$this->eligible('feedback', $actor) || app(RolePreviewContext::class)->isActive()) {
            return $query->whereRaw('1 = 0');
        }
        if ($actor->isAdmin()) {
            return $query;
        }
        return $query->where(function (Builder $query) use ($actor) {
            $query->where('responsible_id', $actor->id);
            foreach (RequestLifecycle::TYPES as $kind => $_) {
                $setting = $this->setting($kind);
                $primaryId = (int) ($setting->responsible_id ?? 0);
                if ($primaryId && (int) ($setting->backup_responsible_id ?? 0) === (int) $actor->id
                    && $this->availableReviewer($kind, $setting)?->id === $actor->id) {
                    $query->orWhere(fn (Builder $coverage) => $coverage->where('kind', $kind)
                        ->where('responsible_id', $primaryId)->whereIn('stage', ['new', 'working', 'waiting_admin']));
                }
            }
        });
    }

    public function availableReviewer(string $kind, ?object $setting = null, ?int $employeeId = null): ?User
    {
        $setting ??= $this->setting($kind);
        $ids = array_values(array_unique(array_filter([
            (int) ($setting->responsible_id ?? 0), (int) ($setting->backup_responsible_id ?? 0),
        ], fn (int $id) => $id > 0 && $id !== $employeeId)));
        if ($ids === []) return null;

        $people = User::activeStaff()->whereIn('id', $ids)->get()->keyBy('id');
        $day = CarbonImmutable::today('Europe/Rome');
        $calendar = app(EmployeeWorkCalendarService::class)->forEmployees($people, $day, $day);
        foreach ($ids as $id) {
            $person = $people->get($id);
            $state = $calendar->get($id)?->first()['state'] ?? 'unknown_schedule';
            if ($this->eligible($kind, $person) && in_array($state, ['planned_work', 'unknown_schedule'], true)) {
                return $person;
            }
        }

        return null;
    }

    public function canCover(RequestWorkflow $flow, User $actor): bool
    {
        if (!$this->eligible($flow->kind, $actor) || (int) $flow->employee_id === (int) $actor->id
            || !in_array($flow->stage, ['new', 'working', 'waiting_admin'], true)) return false;
        $setting = $this->setting($flow->kind);
        return $flow->responsible_id && (int) $flow->responsible_id === (int) ($setting->responsible_id ?? 0)
            && (int) ($setting->backup_responsible_id ?? 0) === (int) $actor->id
            && $this->availableReviewer($flow->kind, $setting)?->id === $actor->id;
    }

    public function canStart(RequestWorkflow $flow, User $actor): bool
    {
        if (!$this->eligible($flow->kind, $actor) || (int) $flow->employee_id === (int) $actor->id) return false;
        if ($this->canCover($flow, $actor)) return true;
        return ($flow->stage === 'new' && (int) $flow->responsible_id === (int) $actor->id)
            || (!$flow->responsible_id && $actor->isAdmin() && in_array($flow->stage, ['new', 'working'], true));
    }

    public function isAssignedReviewer(string $kind, int $requestId, ?User $actor): bool
    {
        return $actor && $this->eligible($kind, $actor) && self::available()
            && !app(RolePreviewContext::class)->isActive()
            && RequestWorkflow::where('kind', $kind)->where('request_id', $requestId)
                ->where('responsible_id', $actor->id)->whereIn('stage', ['working', 'waiting_admin'])->exists();
    }

    public function canManage(RequestWorkflow $flow, User $actor): bool
    {
        if (!$flow->responsible_id) return false;
        return $this->canView($flow, $actor) && $this->eligible($flow->kind, $actor)
            && (int) $flow->responsible_id === (int) $actor->id;
    }

    private function setting(string $kind): ?object
    {
        return DB::table('request_workflow_settings')->where('kind', $kind)->first();
    }

    private function hours(string $kind): int
    {
        return max(1, (int) ($this->setting($kind)->hours ?? 24));
    }

    public function configure(User $actor, string $kind, int $responsible, int $hours): void
    {
        app(RolePreviewContext::class)->assertWritable();
        abort_unless($actor->isAdmin() && $actor->isApproved() && isset(RequestLifecycle::TYPES[$kind]), 403);
        abort_unless($this->eligible($kind, User::find($responsible)) && $hours >= 1 && $hours <= 720, 422);
        DB::table('request_workflow_settings')->updateOrInsert(['kind' => $kind], ['responsible_id' => $responsible, 'hours' => $hours]);
    }

    public function eligibleForAll(User $actor): bool
    {
        if (! $actor->is_active) return false;
        foreach (array_keys(RequestLifecycle::TYPES) as $kind) {
            if (! $this->eligible($kind, $actor)) return false;
        }

        return true;
    }

    public function configureResponsibleForAll(User $actor, int $responsible, ?int $backup = null): void
    {
        app(RolePreviewContext::class)->assertWritable();
        abort_unless($actor->isAdmin() && $actor->isApproved(), 403);
        $person = User::find($responsible);
        abort_unless($person && $this->eligibleForAll($person), 422);
        abort_if($backup === $responsible || ($backup !== null && !($this->eligibleForAll(User::findOrFail($backup)))), 422);

        DB::transaction(function () use ($responsible, $backup) {
            foreach (array_keys(RequestLifecycle::TYPES) as $kind) {
                DB::table('request_workflow_settings')->updateOrInsert(['kind' => $kind], ['responsible_id' => $responsible, 'backup_responsible_id' => $backup]);
            }
        });
    }

    public function sync(string $kind, Model $record, bool $notifyNew = false): ?RequestWorkflow
    {
        if (!self::available() || !$record->exists || !$record->user_id) {
            return null;
        }
        $record = clone $record;
        $record->unsetRelations();
        $completed = app(RequestLifecycle::class)->describe($record, $kind)['completed'];
        return DB::transaction(function () use ($kind, $record, $completed, $notifyNew) {
            $flow = RequestWorkflow::where('kind', $kind)->where('request_id', $record->id)->lockForUpdate()->first();
            if (!$flow && $completed) return null;
            if (!$flow) {
                $flow = RequestWorkflow::firstOrCreate(['kind' => $kind, 'request_id' => $record->id], [
                    'employee_id' => $record->user_id,
                    'responsible_id' => $this->availableReviewer($kind, employeeId: (int) $record->user_id)?->id,
                    'due_at' => ($record->submitted_at ?? $record->created_at ?? now())->copy()->addHours($this->hours($kind)),
                ]);
                if ($flow->wasRecentlyCreated) {
                    $this->event($flow, (int) $record->user_id, 'submitted');
                    if ($notifyNew) $this->notify($flow, $flow->nextActorId(), 'new');
                }
            }
            if (!$completed && $flow->stage === 'closed') {
                $flow->update(['stage' => 'new', 'due_at' => now()->addHours($this->hours($kind)), 'overdue_at' => null, 'reminded_at' => null, 'turn' => $flow->turn + 1]);
                $this->event($flow, null, 'reopened');
            }
            if (!$completed && $record->status === 'in_progress' && $flow->stage === 'new') {
                $flow->update(['stage' => 'working']);
                $this->event($flow, $record->reviewed_by, 'start');
            }
            if ($completed && $flow->stage !== 'closed') {
                if ($flow->due_at && $flow->due_at->isPast() && !$flow->overdue_at) {
                    $flow->overdue_at = now();
                    $this->event($flow, null, 'overdue', $flow->due_at->toIso8601String());
                }
                $flow->forceFill(['stage' => 'closed', 'due_at' => null])->save();
                $this->event($flow, $record->reviewed_by ?? $record->processed_by, 'decision', (string) $record->status);
            }
            if (!$completed && !$flow->responsible_id && in_array($flow->stage, ['new', 'working'], true)
                && ($reviewer = $this->availableReviewer($kind, employeeId: (int) $flow->employee_id))) {
                $flow->update(['responsible_id' => $reviewer->id]);
                $this->event($flow, null, 'assigned', (string) $reviewer->id);
                $this->notify($flow, $flow->nextActorId(), 'assigned');
            }
            return $flow;
        });
    }

    public function assertReviewAllowed(string $kind, Model $record, User $actor): void
    {
        if (!self::available()) return;
        $flow = RequestWorkflow::where('kind', $kind)->where('request_id', $record->id)->first();
        if (!$flow || $flow->stage === 'closed') return;
        abort_if($flow->stage === 'waiting_employee', 409, 'Сначала необходимо получить ответ сотрудника.');
        abort_if(!$flow->responsible_id, 409, 'Сначала возьмите заявку в работу.');
        abort_if($flow->responsible_id && !$actor->isAdmin() && (int) $flow->responsible_id !== (int) $actor->id, 403);
    }
    public function act(RequestWorkflow $flow, User $actor, string $action, string $body = '', ?int $target = null): void
    {
        app(RolePreviewContext::class)->assertWritable();
        DB::transaction(function () use ($flow, $actor, $action, $body, $target) {
            $flow = RequestWorkflow::whereKey($flow->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->canView($flow, $actor) && $flow->stage !== 'closed', 403);
            $record = $this->find($flow->kind, $flow->request_id);
            abort_if(app(RequestLifecycle::class)->describe($record, $flow->kind)['completed'], 409);
            $body = trim($body);
            abort_if(mb_strlen($body) > 4000, 422);
            $manage = $this->canManage($flow, $actor);
            if ($action === 'assign') {
                abort_unless($actor->isAdmin() && $this->eligible($flow->kind, User::find($target)), 403);
                $flow->responsible_id = $target;
                $this->event($flow, $actor->id, 'assigned', (string) $target);
                $flow->save();
                $this->notify($flow, $flow->nextActorId(), 'assigned');
                return;
            }
            if ($action === 'start') {
                abort_unless($this->canStart($flow, $actor), 409, 'Заявка уже в работе или назначена другому сотруднику.');
                $flow->responsible_id = $actor->id;
                if ($flow->stage === 'new') $flow->stage = 'working';
            } elseif ($action === 'ask') {
                abort_unless($manage && $flow->responsible_id && in_array($flow->stage, ['new', 'working', 'waiting_admin'], true), 403);
                abort_if($body === '', 422);
                $flow->stage = 'waiting_employee';
            } elseif ($action === 'reply') {
                abort_unless((int) $flow->employee_id === (int) $actor->id && $flow->stage === 'waiting_employee', 403);
                abort_if($body === '', 422);
                $flow->stage = 'waiting_admin';
            } else {
                abort(422);
            }
            if (in_array($action, ['ask', 'reply'], true)) {
                if ($flow->due_at && $flow->due_at->isPast() && !$flow->overdue_at) {
                    $this->event($flow, null, 'overdue', $flow->due_at->toIso8601String());
                }
                $flow->due_at = now()->addHours($this->hours($flow->kind));
                $flow->overdue_at = null;
                $flow->reminded_at = null;
                $flow->turn++;
            }
            $flow->save();
            $this->event($flow, $actor->id, $action, $body ?: null);
            if ($action !== 'start') $this->notify($flow, $flow->nextActorId(), $action);
        });
    }

    public function checkDeadline(RequestWorkflow $flow): void
    {
        DB::transaction(function () use ($flow) {
            $current = RequestWorkflow::whereKey($flow->id)->lockForUpdate()->first();
            if (!$current || $current->stage === 'closed' || !$current->due_at?->isPast()) {
                return;
            }
            if (!$current->overdue_at) {
                $current->overdue_at = now();
                $this->event($current, null, 'overdue', $current->due_at->toIso8601String());
            }
            if (!$current->reminded_at && $current->nextActorId()) {
                $current->reminded_at = now();
                $this->notify($current, $current->nextActorId(), 'overdue');
            }
            $current->save();
        });
    }
    public function event(RequestWorkflow $flow, ?int $actor, string $type, ?string $body = null): void
    {
        $flow->events()->create(['actor_id' => $actor, 'type' => $type, 'body' => $body]);
    }

    public function notify(RequestWorkflow $flow, ?int $user, string $type): void
    {
        if ($user) NotifyRequestWorkflow::dispatch($user, $flow->kind, (int) $flow->request_id, $type, 'workflow:'.$flow->id.':'.$flow->events()->max('id').':'.$type)->afterCommit();
    }
}
