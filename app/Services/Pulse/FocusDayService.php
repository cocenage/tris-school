<?php

namespace App\Services\Pulse;

use App\Models\Task;
use App\Services\Tasks\PlannerItemContract;
use App\Services\Tasks\PlannerTaskActions;
use App\Services\Tasks\PlannerTaskQueries;
use App\Models\TelegramTopic;
use App\Services\Apartments\ApartmentAccessService;
use App\Services\Apartments\ApartmentAccessRequests;
use App\Services\Telegram\TelegramTopicPresenter;
use Illuminate\Support\Facades\Schema;
use App\Models\User;
use App\Services\Calendar\EmployeeWorkCalendarService;
use App\Services\Calendar\CalendarEventsService;
use App\Services\Authorization\SupervisorPanelAccess;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class FocusDayService
{
    public function __construct(private EmployeeWorkCalendarService $calendar) {}

    public static function assigned(User $user): Builder
    {
        return PlannerTaskQueries::assigned($user);
    }

    public static function outstanding(User $user): Builder
    {
        return PlannerTaskQueries::outstanding($user);
    }

    public function snapshot(User $user, CarbonImmutable $now, ?CarbonImmutable $selected = null): array
    {
        $selected ??= $now;
        $isToday = $selected->toDateString() === $now->toDateString();
        $hasSubtaskDeadlines = Schema::hasTable('task_checklist_items') && Schema::hasColumn('task_checklist_items', 'deadline_at');
        $tasks = PlannerTaskQueries::forDay($user, $selected, $isToday)->with(['room', 'assignees:id,name', 'assignee:id,name'])
            ->when(Schema::hasTable('task_checklist_items'), fn ($query) => $query->with($hasSubtaskDeadlines
                ? 'checklistItems:id,task_id,title,deadline_at,is_done,sort_order'
                : 'checklistItems:id,task_id,title,is_done,sort_order'))
            ->get()
            ->reject(fn (Task $task) => $task->is_academy_onboarding && $task->isDone());
        $marks = DB::table('focus_task_completions')->where('user_id', $user->id)
            ->whereIn('task_id', $tasks->modelKeys())->pluck('completed_at', 'task_id');
        $chatUrls = [];
        $allowedIds = collect();
        $visibleApartments = collect();
        $requestableApartments = collect();
        $apartmentIds = $tasks->pluck('apartment_id')->filter()->unique()->values();
        if ($apartmentIds->isNotEmpty()) {
            try {
                $visibleApartments = app(ApartmentAccessService::class)->visibleQuery($user)->whereIn('id', $apartmentIds)
                    ->get(['id', 'name', 'address', 'district'])->keyBy('id');
                $allowedIds = $visibleApartments->keys();
                $requests = app(ApartmentAccessRequests::class);
                $missingWorkIds = $tasks->filter(fn (Task $task) => in_array($task->taskType(), ['cleaning', 'control'], true))
                    ->pluck('apartment_id')->filter()->unique()->diff($allowedIds);
                if ($missingWorkIds->isNotEmpty() && ApartmentAccessRequests::available() && $requests->canRequest($user)) {
                    $requestableApartments = $requests->catalog($user)->whereIn('id', $missingWorkIds)->pluck('name', 'id');
                }
                if ($allowedIds->isNotEmpty() && Schema::connection('analytics')->hasTable('telegram_topics') && Schema::connection('analytics')->hasTable('telegram_chats')) {
                    $presenter = app(TelegramTopicPresenter::class);
                    $query = TelegramTopic::query()->whereIn('apartment_id', $allowedIds)
                        ->where('is_enabled', true)->whereHas('chat', fn ($query) => $query->where('is_enabled', true))->with('chat');
                    $presenter->scopeApartmentTopics($query);
                    foreach ($query->get()->groupBy('apartment_id') as $id => $topics) {
                        if ($topics->count() === 1) {
                            $chatUrls[$id] = $presenter->telegramUrl($topics->first());
                        }
                    }
                }
            } catch (\Throwable $exception) {
                report($exception);
                // Telegram analytics must not prevent the planner from loading.
            }
        }
        $shiftPlan = in_array($user->role, ['admin', 'supervisor'], true) && Schema::hasTable('shift_plans')
            ? \App\Models\ShiftPlan::query()->whereDate('date', $selected->toDateString())->first() : null;
        $activityTasks = collect(\App\Services\Tasks\ShiftPlanWork::rows($shiftPlan, \App\Services\Tasks\ShiftPlanWork::ACTIVITY_SOURCE))
            ->filter(fn (array $row) => in_array((int) $user->id, array_map('intval', $row['assignees'] ?? []), true))
            ->keyBy('task_id');
        $items = $tasks->map(function (Task $task) use ($user, $marks, $now, $isToday, $chatUrls, $allowedIds, $visibleApartments, $requestableApartments, $activityTasks, $hasSubtaskDeadlines): array {
            $activity = $activityTasks->get($task->id);
            $marked = $marks->get($task->id);
            $time = $task->starts_at ?? $task->deadline_at;
            $done = $task->is_academy_onboarding ? $task->isDone() : ($marked !== null || $task->isDone());
            $url = $task->is_academy_onboarding
                ? route('page-home', ['guide' => 1], false)
                : route('page-tasks.show', ['task' => $task->id], false);
            if ($task->taskType() === 'cleaning' && $task->apartment_id) {
                if ($allowedIds->contains($task->apartment_id)) {
                    $url = route('page-apartments.show', ['apartment' => $task->apartment_id], false);
                } elseif ($requestableApartments->has($task->apartment_id)) {
                    $url = route('page-apartments', ['onlyAccessible' => 0, 'search' => $requestableApartments->get($task->apartment_id)], false);
                }
            }
            // Open the existing action form, without bypassing its authorization or changing its draft.
            if (! $done && ! $task->is_academy_onboarding && $user->isApproved() && $user->is_active) {
                if ($user->canViewAllStaffActivity()) {
                    if ($task->taskType() === 'control') {
                        $url = route(config('focus-v2.enabled') ? 'page-checks.control.focus-v2' : 'page-checks.control.focus', ['task' => $task->id], false);
                    } elseif ($task->taskType() === 'coaching') {
                        $url = route('page-coachings.create', ['task' => $task->id], false);
                    }
                }
                if ($task->taskType() === 'antigoccia' && (! $task->apartment_id || $allowedIds->contains($task->apartment_id))) {
                    $url = route('antigoccia.index', $task->apartment_id ? ['apartment' => $task->apartment_id] : [], false);
                }
            }
            $untimedShiftTask = $activity !== null || ($task->room?->description === 'shift-plan-v1' && $time?->copy()->setTimezone('Europe/Rome')->format('H:i') === '00:00');
            $dateOnly = $task->deadline_has_time === false && ! $task->starts_at;
            return [
                'id' => $task->id,
                'kind' => $task->is_academy_onboarding ? 'onboarding' : $task->taskType(),
                'apartment_chat_url' => $chatUrls[$task->apartment_id] ?? null,
                'type_label' => $task->is_academy_onboarding ? 'Обучение' : ($activity['label'] ?? $task->typeLabel()),
                'subtitle' => $activity['subtitle'] ?? null,
                'title' => $task->is_academy_onboarding ? 'Знакомство с Академией'
                    : $task->plannerTitle($visibleApartments->get($task->apartment_id), $requestableApartments->get($task->apartment_id)),
                'partners' => $task->assignees->concat($task->assignee ? [$task->assignee] : [])->unique('id')
                    ->reject(fn ($person) => (int) $person->id === (int) $user->id)->pluck('name')->values()->all(),
                'description' => $task->is_academy_onboarding ? null : (app()->environment('mobiledev') ? trim(str_replace('[mobile-dev:focus-screenshot:v1]', '', (string) $task->description)) : $task->description),
                'detail_sheet' => ! $task->is_academy_onboarding && $url === route('page-tasks.show', ['task' => $task->id], false),
                'time' => $task->is_academy_onboarding || $untimedShiftTask || $dateOnly ? null : $time?->copy()->setTimezone('Europe/Rome')->format('H:i'),
                'sort_at' => $task->is_academy_onboarding ? 0 : ($untimedShiftTask || $dateOnly ? null : $time?->timestamp),
                'starts_at' => $task->is_academy_onboarding || $untimedShiftTask ? null : $task->starts_at?->toIso8601String(),
                'deadline_at' => $task->is_academy_onboarding ? null : $task->deadline_at?->toIso8601String(),
                'deadline_has_time' => $task->deadline_has_time !== false,
                'duration_minutes' => $task->duration_minutes,
                'recurring' => (bool) $task->task_recurrence_id,
                'done' => $done,
                'editable' => $isToday && ! $task->isDone() && ! $task->is_academy_onboarding,
                'marked_at' => $marked ? CarbonImmutable::parse($marked, config('app.timezone'))->toIso8601String() : null,
                'overdue' => ! $done && $task->deadline_at && ($task->deadline_has_time === false
                    ? $task->deadline_at->toDateString() < $now->toDateString() : $task->deadline_at->lt($now)),
                'url' => $url,
                'subtasks' => ! $task->is_academy_onboarding && $task->relationLoaded('checklistItems')
                    ? $task->checklistItems->map(fn ($item) => [
                        'id' => $item->id,
                        'title' => $item->title,
                        'done' => $item->is_done,
                        'url' => route('focus.task.subtask', ['task' => $task->id, 'item' => $item->id], false),
                    ] + ($hasSubtaskDeadlines ? [
                        'time' => $item->deadline_at?->copy()->setTimezone('Europe/Rome')->format('H:i'),
                        'deadline_at' => $item->deadline_at?->toIso8601String(),
                    ] : []))->values()->all() : [],
                'completion_url' => $task->is_academy_onboarding ? null : route('focus.task.completion', ['task' => $task->id], false),
            ];
        })->sortBy(fn (array $item) => $item['sort_at'] ?? PHP_INT_MAX)->values()->all();

        $local = $now->setTimezone('Europe/Rome');
        $today = $local->toDateString();
        $yesterday = $local->subDay()->toDateString();
        $tomorrow = $local->addDay()->toDateString();
        $selectedDate = $selected->toDateString();
        if (Schema::hasTable('tea_meetings') && !app(\App\Services\RolePreviewContext::class)->isActive()) {
            $items = collect(array_merge($items,\App\Models\TeaMeeting::tasks($user,$selectedDate,$now)))
                ->sortBy(fn($item)=>$item['sort_at'] ?? PHP_INT_MAX)->values()->all();
        }
        $window = \App\Services\Tasks\DailyFormTaskWindow::class;
        $settings = \App\Services\Tasks\DailyTaskSettings::class;
        $planKind = $settings::PLAN;
        $closeKind = $settings::CLOSE;
        $history = \App\Services\Tasks\DailyFormTaskHistory::class;

        // Shared plan: a publication closes the same dated reminder for every assignee.
        if (Schema::hasTable('shift_plans')) {
            $assigned = $settings::assigned($planKind, $user);
            $dates = $isToday ? ($assigned ? [$today, $tomorrow] : [])
                : ($selectedDate < $today ? [$selected->addDay()->toDateString()] : []);
            foreach ($dates as $planningDate) {
                $plan = \App\Models\ShiftPlan::query()->whereDate('date', $planningDate)->whereNotNull('published_at')->first();
                if ($isToday && $planningDate === $today && $plan && $plan->published_at->setTimezone('Europe/Rome')->toDateString() < $today) {
                    continue; // Already completed on the preceding evening.
                }
                if ((! $isToday && ! $history::contains($user, $planKind, $planningDate))
                    || ($isToday && $local->lt($window::opensAt($planKind, $planningDate, $settings::get($planKind)['start_time'])))) {
                    continue;
                }
                $items[] = $this->dailyFormItem($user, $planKind, $planningDate, $local, $plan?->published_at !== null,
                    ($settings::canPlan($user) && ($planningDate >= $today || $plan))
                        ? route('page-shift-plan', ['date' => $planningDate], false) : null,
                    $plan?->published_at?->toIso8601String(), ! $isToday);
            }
        }

        // Reports retain their existing per-author identity and Telegram receipt.
        if (in_array($user->role, $settings::roles($closeKind), true) && Schema::hasTable('shift_close_reports')) {
            $service = \App\Services\ShiftCloseService::class;
            $dates = $isToday ? [$yesterday, $today] : [$selectedDate];
            foreach ($dates as $reportDate) {
                $report = $service::report($user, $reportDate);
                $submitted = $report?->submitted_at !== null;
                if (! $submitted && ($isToday
                    ? (! $settings::assigned($closeKind, $user) || ! $service::eligible($user, $reportDate, $local)
                        || $local->lt($window::opensAt($closeKind, $reportDate, $settings::get($closeKind)['start_time'])))
                    : ($selectedDate >= $today || ! $history::contains($user, $closeKind, $reportDate)))) {
                    continue;
                }
                // A report finished before midnight already belongs to yesterday's history.
                if ($isToday && $reportDate === $yesterday && $submitted
                    && $report->submitted_at->setTimezone('Europe/Rome')->toDateString() < $today) {
                    continue;
                }
                $items[] = $this->dailyFormItem($user, $closeKind, $reportDate, $local, $submitted,
                    ($submitted || $service::eligible($user, $reportDate, $local))
                        ? route('page-shift-close', ['date' => $reportDate], false) : null,
                    $report?->submitted_at?->toIso8601String(), ! $isToday);
            }
        }

        // A single derived task, never manually completed or copied to another date.
        if ($isToday && ($pendingRecommendations = app(\App\Services\Controls\ControlRecommendations::class)->pending($user))->isNotEmpty()) {
            $items[] = [
                'id' => 'control-recommendations-'.$user->id,
                'kind' => 'control_recommendations',
                'title' => 'Рекомендации',
                'type_label' => 'Рекомендации',
                'subtitle' => 'Ожидают заполнения: '.$pendingRecommendations->count(),
                'time' => null,
                'sort_at' => null,
                'done' => false,
                'editable' => false,
                'marked_at' => null,
                'overdue' => false,
                'url' => null,
                'detail_sheet' => true,
                'recommendations' => $pendingRecommendations->map(fn ($draft) => [
                    'id' => $draft->control_response_id,
                    'employee' => $draft->response->cleaner?->name ?? 'Сотрудник',
                    'avatar' => $draft->response->cleaner?->avatar_url,
                    'profile_url' => \App\Services\EmployeeDossier::canView($user, $draft->response->cleaner)
                        ? route('page-users.show', ['employee' => $draft->response->cleaner_id], false) : null,
                    'error_count' => (int) $draft->response->errors_count,
                    'apartment' => $draft->response->apartment?->name ?? 'Квартира',
                    'date' => $draft->response->inspection_date?->format('d.m.Y') ?? $draft->created_at->format('d.m.Y'),
                    'body' => (string) $draft->body,
                    'save_url' => route('control-recommendations.save', ['controlResponse' => $draft->control_response_id], false),
                    'media_url' => route('control-recommendations.media.index', ['controlResponse' => $draft->control_response_id], false),
                    'result_url' => route('page-profile.checks.result', ['controlResponse' => $draft->control_response_id, 'from' => 'recommendations'], false),
                ])->values()->all(),
                'completion_url' => null,
            ];
        }

        if ($isToday && \App\Services\Forms\RequestWorkflowService::available()) {
            $workflowService = app(\App\Services\Forms\RequestWorkflowService::class);
            $flows = \App\Models\RequestWorkflow::where('stage', '!=', 'closed')
                ->where(fn ($query) => $query->where('employee_id', $user->id)->orWhere('responsible_id', $user->id))->get();
            foreach ($flows as $flow) {
                if (((int) $flow->responsible_id !== (int) $user->id && $flow->nextActorId() !== (int) $user->id)
                    || !$workflowService->canView($flow, $user)) continue;
                $items[] = [
                    'id' => 'request-workflow-'.$flow->id,
                    'kind' => 'request_workflow',
                    'title' => $flow->plannerTitle((int) $user->id),
                    'type_label' => $flow->kind === 'feedback' ? 'Обращение' : 'Заявка',
                    'subtitle' => $flow->stageLabel(),
                    'time' => $flow->due_at?->copy()->timezone('Europe/Rome')->format('H:i'),
                    'sort_at' => $flow->due_at?->timestamp,
                    'deadline_at' => $flow->due_at?->toIso8601String(),
                    'done' => false,
                    'editable' => false,
                    'marked_at' => null,
                    'overdue' => $flow->due_at && $flow->due_at->lt($now),
                    'url' => route('page-applications.workflows', $flow->id, false),
                    'detail_sheet' => false,
                    'completion_url' => null,
                ];
            }
        }
        $days = null;
        if (in_array($user->role, ['cleaner', 'supervisor'], true)) {
            $start = $selected->startOfMonth()->startOfWeek(1);
            $end = $selected->endOfMonth()->endOfWeek(0);
            $days = $this->calendar->forEmployee($user, $start, $end)->values()
                ->map(fn (array $day) => ['date' => $day['date'], 'state' => $day['state'], 'pending' => (bool) $day['pending'], 'request_declined' => (bool) ($day['request_declined'] ?? false)])->all();
        }

        $assignment = null;
        if ($shiftPlan) {
            $row = collect($shiftPlan->assignments ?? [])->first(fn ($item) => (int) $item['user_id'] === (int) $user->id);
            if ($row && $activityTasks->keys()->intersect($tasks->modelKeys())->isEmpty()) {
                $assignment = [
                    'title' => \App\Services\ShiftPlanService::assignmentTitle($row),
                    'districts' => array_map(fn ($key) => \App\Services\Telegram\ScheduledControlTypes::DISTRICTS[$key] ?? $key, $row['districts']),
                    'note' => $row['note'] ?? '',
                ];
            }
        }

        return ['tasks' => array_map([PlannerItemContract::class, 'attach'], $items), 'calendar' => $days, 'shift_assignment' => $assignment,
            'calendar_url' => $days !== null ? route('page-profile.calendar', [], false) : null,
            'work_week_url' => route('planner.work-week', [], false)];
    }

    private function dailyFormItem(User $user, string $kind, string $date, CarbonImmutable $now, bool $submitted, ?string $url, ?string $markedAt, bool $historical = false): array
    {
        $window = \App\Services\Tasks\DailyFormTaskWindow::class;
        $plan = $kind === \App\Services\Tasks\DailyTaskSettings::PLAN;
        $skipped = Schema::hasTable('daily_form_task_skips') && DB::table('daily_form_task_skips')
            ->where(['user_id' => $user->id, 'kind' => $kind, 'form_date' => $date])->exists();
        $state = $window::state($kind, $date, $now, $submitted, $skipped);
        $title = $plan ? 'График дежурств' : 'Итоги дня';

        return [
            'id' => $plan ? 'shift-plan-'.$date : 'shift-close-'.$user->id.'-'.$date,
            'kind' => $kind, 'title' => $title, 'type_label' => $title,
            'subtitle' => $historical ? CarbonImmutable::parse($date, 'Europe/Rome')->locale('ru')->translatedFormat('j F') : $window::subtitle($kind, $date, $now),
            'form_date' => $date, 'daily_state' => $state,
            'archived' => in_array($state, ['skipped', 'expired'], true),
            'time' => null, 'sort_at' => null, 'done' => $submitted,
            'editable' => false, 'marked_at' => $markedAt,
            'overdue' => $state === 'active' && ($plan ? $date === $now->toDateString() : $date < $now->toDateString()),
            'url' => $url, 'completion_url' => null,
            'skip_url' => ! $historical && Schema::hasTable('daily_form_task_skips') && in_array($state, ['active', 'skipped'], true)
                ? route('focus.daily-form.skip', [], false) : null,
        ];
    }

    public function skipDailyForm(User $user, string $kind, string $date, bool $skip, CarbonImmutable $now): void
    {
        app(PlannerTaskActions::class)->skipDailyForm($user, $kind, $date, $skip, $now);
    }

    public function planner(User $viewer, CarbonImmutable $now, CarbonImmutable $selected, string $scope, ?int $employeeId): array
    {
        $start = $selected->startOfMonth()->startOfWeek(1);
        $end = $selected->endOfMonth()->endOfWeek(0);
        $date = $selected->toDateString();
        if ($scope === 'mine') {
            $result = $this->snapshot($viewer, $now, $selected) + ['scope' => 'mine', 'date' => $date];
            $projection = $result['calendar'] !== null ? $this->calendar->forEmployees([$viewer], $start, $end) : collect();
            return $result + ['request_history' => $this->requestHistory($viewer, $viewer, $projection->get($viewer->id, collect())->get($date, []))]
                + $this->calendarEvents($viewer, $selected, collect([$viewer]), $projection, personalWeek: true)
                + ['personal_month_tasks' => $this->personalMonthTasks($viewer, $start, $end)];
        }

        abort_unless(in_array($viewer->role, ['admin', 'supervisor'], true), 403);
        Gate::forUser($viewer)->authorize('view-employee-calendars');
        $employees = User::query()->activeStaff()->whereIn('role', ['cleaner', 'supervisor'])
            ->orderBy('name')->orderBy('id')->get();
        if ($scope === 'employee') {
            $employee = $employees->firstWhere('id', $employeeId);
            abort_unless($employee, 404);
            $projection = $this->calendar->forEmployees([$employee], $start, $end);
            return ['scope' => 'employee', 'date' => $date,
                'employee' => ['id' => $employee->id, 'name' => $employee->name, 'avatar' => $employee->avatar_url],
                'calendar' => $projection->get($employee->id)->values()->map(fn (array $day) => [
                    'date' => $day['date'], 'state' => $day['state'], 'pending' => (bool) $day['pending'],
                    'request_declined' => ((int) $viewer->id === (int) $employee->id || app(SupervisorPanelAccess::class)->canViewCalendarType($viewer, 'vacation')) && (bool) ($day['request_declined'] ?? false),
                ])->all(), 'tasks' => [],
                'calendar_url' => route('employees.calendar', ['employee' => $employee->id], false),
                'profile_url' => $viewer->canViewAllStaffActivity() && ! app(\App\Services\RolePreviewContext::class)->isActive()
                    ? route('page-users.show', ['employee' => $employee->id], false) : null,
                'request_history' => $this->requestHistory($viewer, $employee, $projection->get($employee->id)->get($date, [])),
                'change_day_url' => app(\App\Services\Calendar\EmployeeWorkCalendarManagementService::class)->canChangeOperationalDay($viewer, $employee)
                    ? route('focus.employee.day', ['employee' => $employee->id], false) : null]
                + $this->calendarEvents($viewer, $selected, collect([$employee]), $projection);
        }

        $projection = $this->calendar->forEmployees($employees, $start, $end);
        $days = [];
        for ($cursor = $start; $cursor->lte($end); $cursor = $cursor->addDay()) {
            $key = $cursor->toDateString();
            $states = $employees->where('role', 'cleaner')->map(fn ($person) =>
                $projection->get($person->id)?->get($key)['state'] ?? 'unknown_schedule')
                ->reject(fn ($state) => $state === 'not_employed');
            $total = $states->count();
            $working = $states->filter(fn ($state) => $state === 'planned_work')->count();
            $unknown = $states->filter(fn ($state) => $state === 'unknown_schedule')->count();
            // Confirmed availability is a conservative lower bound; unknown staff are not counted as working.
            $percent = $total > 0 && $unknown < $total ? (int) round(100 * $working / $total) : null;
            $days[] = ['date' => $key, 'working' => $working, 'total' => $total, 'unknown' => $unknown,
                'level' => $percent === null ? 'unknown' : ($percent < 60 ? 'critical' : ($percent < 80 ? 'warning' : 'good')),
                'partial' => $unknown > 0, 'working_percent' => $percent];
        }
        $people = $employees->map(function (User $employee) use ($projection, $date): array {
            $day = $projection->get($employee->id)?->get($date);
            $state = $day['state'] ?? 'unknown_schedule';
            $label = match ($state) {
                'planned_work' => 'Работает',
                'regular_day_off' => 'Регулярный выходной',
                'no_work' => 'Работа не назначена',
                'approved_absence' => 'Согласованное отсутствие',
                default => 'График не подтверждён',
            };
            if ($state === 'regular_day_off' && collect($day['sources'] ?? [])->contains(fn ($source) => $source['type'] === 'manual_adjustment'
                && ($source['state'] ?? null) === 'regular_day_off' && ! ($source['superseded'] ?? false) && ! ($source['is_reversal'] ?? false))) {
                $label = 'Внеплановый выходной';
            }
            if ($state === 'approved_absence') {
                $sources = collect($day['sources'] ?? [])->reject(fn ($source) => ($source['superseded'] ?? false) || ($source['is_reversal'] ?? false));
                $manual = $sources->last(fn ($source) => $source['type'] === 'manual_adjustment'
                    && in_array($source['category'] ?? null, ['vacation', 'day_off', 'unpaid_leave'], true));
                $kind = $manual['category'] ?? ($sources->contains(fn ($source) => $source['type'] === 'vacation' && ($source['status'] ?? null) === 'approved') ? 'vacation'
                    : ($sources->contains(fn ($source) => $source['type'] === 'day_off' && ($source['status'] ?? null) === 'approved') ? 'day_off' : null));
                $label = match ($kind) {
                    'vacation' => 'Отпуск', 'day_off' => 'Выходной', 'unpaid_leave' => 'Неоплачиваемый отпуск',
                    default => $label,
                };
            }
            return ['id' => $employee->id, 'name' => $employee->name,
                'role' => $employee->role, 'state' => $state, 'label' => $label, 'pending' => (bool) ($day['pending'] ?? false)];
        })->reject(fn ($person) => $person['state'] === 'not_employed')->values()->all();

        $byRole = [];
        foreach (['cleaner', 'supervisor'] as $role) {
            $group = collect($people)->where('role', $role)->values();
            $working = $group->where('state', 'planned_work')->values();
            $unknown = $group->where('state', 'unknown_schedule')->values();
            $absent = $group->whereNotIn('state', ['planned_work', 'unknown_schedule'])->values();
            $byRole[$role] = [
                'total' => $group->count(), 'working' => $working->count(), 'unknown' => $unknown->count(),
                'absent' => $absent->count(), 'absent_people' => $absent->all(),
                'people' => $role === 'supervisor' ? $group->all() : [],
            ];
        }
        return ['scope' => 'team', 'date' => $date, 'calendar' => $days, 'staff_summary' => $byRole, 'tasks' => []]
            + $this->calendarEvents($viewer, $selected, $employees, $projection, includeTasks: false);
    }

    /**
     * Team data is additive to the personal grid. The team planner enforces
     * the role and Gate; shared work/holiday events remain in the base layer.
     */
    public function teamCalendarOverlay(User $viewer, CarbonImmutable $now, CarbonImmutable $selected): array
    {
        $team = $this->planner($viewer, $now, $selected, 'team', null);
        $otherAbsence = fn (array $event): bool => in_array($event['type'], ['vacation', 'day_off'], true)
            && isset($event['employee_id']) && (int) $event['employee_id'] !== (int) $viewer->id;

        return [
            'calendar' => $team['calendar'],
            'staff_summary' => $team['staff_summary'],
            'events' => array_values(array_filter($team['events'], $otherAbsence)),
            'month_events' => array_values(array_filter($team['month_events'], $otherAbsence)),
        ];
    }

    public function calendarStatistics(User $viewer, CarbonImmutable $selected, string $scope, ?int $employeeId, string $period): ?array
    {
        if ($scope === 'team') {
            return null;
        }

        $employee = $viewer;
        if ($scope === 'employee') {
            abort_unless(in_array($viewer->role, ['admin', 'supervisor'], true), 403);
            Gate::forUser($viewer)->authorize('view-employee-calendars');
            $employee = User::query()->activeStaff()->whereIn('role', ['cleaner', 'supervisor'])->findOrFail($employeeId);
        }

        [$start, $end] = match ($period) {
            'quarter' => [$selected->startOfQuarter(), $selected->endOfQuarter()],
            'year' => [$selected->startOfYear(), $selected->endOfYear()],
            default => [$selected->startOfMonth(), $selected->endOfMonth()],
        };

        $counts = ['work_days' => 0, 'regular_days_off' => 0, 'additional_days_off' => 0,
            'vacation_days' => 0, 'unpaid_leave_days' => 0, 'rejected_requests' => 0];
        $labels = ['work_days' => 'Рабочий день', 'regular_days_off' => 'Выходной по графику',
            'additional_days_off' => 'Дополнительный выходной', 'vacation_days' => 'Отпуск', 'unpaid_leave_days' => 'Отгул'];
        $history = [];
        $rejected = [];

        foreach ($this->calendar->forEmployee($employee, $start, $end) as $day) {
            $sources = collect($day['sources'] ?? [])->reject(fn (array $source): bool => ($source['superseded'] ?? false) || ($source['is_reversal'] ?? false));
            $manualCategory = $sources->last(fn (array $source): bool => ($source['type'] ?? null) === 'manual_adjustment')['category'] ?? null;
            $manualDayOff = $sources->contains(fn (array $source): bool => ($source['type'] ?? null) === 'manual_adjustment'
                && ((($source['new_state']['replacement_state'] ?? null) === 'regular_day_off' && ($source['replacement_date'] ?? null) === $day['date'])
                    || (($source['new_state']['state'] ?? null) === 'regular_day_off' && ($source['starts_on'] ?? null) === $day['date'])));
            $metric = match ($day['state']) {
                'planned_work' => 'work_days',
                'regular_day_off' => $manualDayOff || $manualCategory === 'day_off' ? 'additional_days_off' : 'regular_days_off',
                'approved_absence' => $manualCategory === 'vacation'
                    || $sources->contains(fn (array $source): bool => ($source['type'] ?? null) === 'vacation' && ($source['status'] ?? null) === 'approved')
                        ? 'vacation_days'
                        : ($manualCategory === 'unpaid_leave' ? 'unpaid_leave_days' : 'additional_days_off'),
                default => null,
            };

            if ($metric !== null) {
                $counts[$metric]++;
                $history[] = ['key' => $metric, 'date' => $day['date'], 'title' => $labels[$metric]];
            }

            foreach ($sources as $source) {
                if (! in_array($source['type'] ?? null, ['day_off', 'vacation'], true)
                    || ($source['status'] ?? null) !== 'rejected') {
                    continue;
                }
                $requestKey = (string) ($source['request_id'] ?? $source['request_day_id'] ?? '');
                if ($requestKey === '' || isset($rejected[$requestKey])) {
                    continue;
                }
                $rejected[$requestKey] = true;
                $history[] = ['key' => 'rejected_requests', 'date' => $day['date'],
                    'title' => ($source['type'] === 'vacation' ? 'Отпуск' : 'Выходной').' — отказано'];
            }
        }

        $counts['rejected_requests'] = count($rejected);
        usort($history, fn (array $left, array $right): int => $right['date'] <=> $left['date']);

        return ['period' => $period, 'from' => $start->toDateString(), 'through' => $end->toDateString(),
            'counts' => $counts, 'history' => $history];
    }

    // Reasons and review details are returned only for the selected date, never
    // in the month grid or to a viewer without absence-calendar access.
    private function requestHistory(User $viewer, User $employee, array $day): array
    {
        if ((int) $viewer->id !== (int) $employee->id
            && ! app(SupervisorPanelAccess::class)->canViewCalendarType($viewer, 'vacation')) {
            return [];
        }

        return collect($day['sources'] ?? [])->filter(fn (array $source) =>
            (in_array($source['type'], ['day_off', 'vacation'], true) || ($source['type'] === 'manual_adjustment' && (in_array($source['category'] ?? null, ['day_off','unpaid_leave','vacation'], true) || ($source['state'] ?? null) === 'regular_day_off') && ! ($source['is_reversal'] ?? false))))
            ->map(fn (array $source) => [
                'id' => $source['type'].'-'.($source['request_day_id'] ?? $source['id']),
                'type' => $source['type'] === 'manual_adjustment' ? 'manual_adjustment' : $source['type'],
                'status' => $source['status'] ?? 'approved',
                'state' => $source['state'] ?? null,
                'reason' => $source['reason'],
                'admin_comment' => $source['admin_comment'] ?? null,
                'reviewer_name' => $source['reviewer_name'] ?? $source['actor_name'] ?? null,
                'reviewed_at' => $source['reviewed_at'] ?? null,
                'superseded' => (bool) $source['superseded'],
            ])->values()->all();
    }

    /**
     * Personal calendar markers only. Unlike shared calendar events, visibility
     * is the same assigned-task scope as the planner, including for admins.
     */
    private function personalMonthTasks(User $viewer, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $through = $end->addDay()->startOfDay();
        $hasSubtasks = Schema::hasTable('task_checklist_items') && Schema::hasColumn('task_checklist_items', 'deadline_at');
        $inRange = fn ($query, string $column) => $query->where($column, '>=', $start)->where($column, '<', $through);
        $tasks = PlannerTaskQueries::assigned($viewer)
            ->where('status', '!=', 'cancelled')
            ->where(function (Builder $query) use ($inRange, $hasSubtasks): void {
                $query->where(fn (Builder $q) => $inRange($q, 'starts_at'))
                    ->orWhere(fn (Builder $q) => $inRange($q, 'deadline_at'));
                if ($hasSubtasks) {
                    $query->orWhereHas('checklistItems', fn (Builder $q) => $inRange($q, 'deadline_at'));
                }
            })
            ->when($hasSubtasks, fn (Builder $query) => $query->with(['checklistItems' => fn ($q) => $inRange($q, 'deadline_at')]))
            ->get(['id', 'title', 'starts_at', 'deadline_at', 'deadline_has_time', 'duration_minutes']);
        $first = $start->toDateString();
        $last = $end->toDateString();

        return $tasks->flatMap(function (Task $task) use ($first, $last, $hasSubtasks): array {
            $start = $task->starts_at?->copy()->setTimezone('Europe/Rome');
            $deadline = $task->deadline_at?->copy()->setTimezone('Europe/Rome');
            $slots = [];
            $url = route('page-tasks.show', ['task' => $task->id], false);
            if ($start) {
                $end = $task->duration_minutes > 0 ? $start->copy()->addMinutes($task->duration_minutes) : null;
                $slots[$start->toDateString()][] = [
                    'id' => 'task-'.$task->id.'-start', 'title' => $task->title, 'type' => 'tasks',
                    'time_start' => $start->format('H:i'),
                    'time_end' => $end && $end->isSameDay($start) ? $end->format('H:i') : null,
                    'url' => $url,
                ];
            }
            if ($deadline && (! $start || ! $deadline->isSameDay($start))) {
                $slots[$deadline->toDateString()][] = [
                    'id' => 'task-'.$task->id.'-deadline', 'title' => $task->title, 'type' => 'tasks',
                    'time_start' => $task->deadline_has_time === false ? null : $deadline->format('H:i'),
                    'time_end' => null, 'url' => $url,
                ];
            }
            if ($hasSubtasks) {
                foreach ($task->checklistItems as $item) {
                    if (! $item->deadline_at) {
                        continue;
                    }
                    $time = $item->deadline_at->copy()->setTimezone('Europe/Rome');
                    $slots[$time->toDateString()][] = [
                        'id' => 'subtask-'.$item->id, 'title' => $item->title, 'type' => 'tasks',
                        'time_start' => $time->format('H:i'),
                        'time_end' => null, 'url' => $url,
                    ];
                }
            }
            return collect($slots)->filter(fn ($items, string $date) => $date >= $first && $date <= $last)
                ->map(fn (array $items, string $date) => [
                    'id' => 'personal-task-'.$task->id.':'.$date,
                    'title' => $task->title, 'type' => 'tasks', 'start' => $date, 'end' => $date, 'priority' => 100,
                    'schedule_items' => $items,
                ])->values()->all();
        })->values()->all();
    }

    private function calendarEvents(User $viewer, CarbonImmutable $selected, $employees, $projection, bool $includeTasks = true, bool $personalWeek = false): array
    {
        $allowed = app(SupervisorPanelAccess::class)->allowedCalendarTypes($viewer);
        $start = $selected->startOfMonth()->startOfWeek(1);
        $end = $selected->endOfMonth()->endOfWeek(0);
        $date = $selected->toDateString();
        $from = Carbon::parse($start->toDateString(), 'Europe/Rome')->startOfDay();
        $through = Carbon::parse($end->toDateString(), 'Europe/Rome')->endOfDay();
        $items = [];
        $month = [];
        $regular = [];
        $events = app(CalendarEventsService::class)->getExpandedEvents($from, $through)
            ->filter(fn (array $event) => in_array($event['type'], $allowed, true)
                && in_array($event['type'], ['workflow', 'finance', 'holiday', 'peak', 'strike'], true));
        if ($includeTasks && in_array('tasks', $allowed, true)) {
            $events = $events->merge(app(\App\Services\Calendar\TaskCalendarEventService::class)->getEvents($viewer, $from, $through));
        }
        if ($personalWeek) {
            $events = $events->merge(app(\App\Services\Calendar\PersonalWorkWeek::class)->events($viewer, $from, $through));
        }
        foreach ($events as $event) {
            $row = ['id' => (string) $event['id'], 'title' => $event['title'], 'type' => $event['type'],
                'subtype' => $event['subtype'] ?? null, 'start' => $event['start']->toDateString(),
                'end' => $event['end']->toDateString(), 'priority' => (int) ($event['priority'] ?? 0)];
            if ($event['type'] === 'personal_work') {
                $row['time_start'] = $event['meta']['time_start'];
                $row['time_end'] = $event['meta']['time_end'];
            }
            $month[] = $row;
            if ($date >= $row['start'] && $date <= $row['end']) {
                $items[] = $row + ['description' => $event['description'] ?? null,
                    'time' => $event['meta']['display_time'] ?? $event['meta']['deadline_time'] ?? null,
                    'url' => isset($event['source_id']) && ($event['source'] ?? null) === 'task'
                        ? route('page-tasks.show', ['task' => $event['source_id']], false) : null];
            }
        }

        // Build absence tracks from effective request-day projections, not a min/max
        // range across rejected or superseded days. Reasons are sent only for the selected day.
        foreach ($employees as $employee) {
            $own = (int) $employee->id === (int) $viewer->id;
            $canSeeAbsence = $own || in_array('vacation', $allowed, true);
            if (! $canSeeAbsence) {
                continue;
            }
            $ranges = [];
            foreach ($projection->get($employee->id, collect()) as $key => $day) {
                if ($day['state'] === 'not_employed') {
                    continue;
                }
                if ($key === $date && $day['state'] === 'regular_day_off') {
                    $regular[] = ['id' => $employee->id, 'name' => $employee->name];
                }
                foreach ($day['sources'] ?? [] as $source) {
                    if (! in_array($source['type'], ['vacation', 'day_off'], true) || $source['superseded']
                        || ! in_array($source['status'], ['approved', 'pending'], true)) {
                        continue;
                    }
                    $type = $source['type'];
                    $label = $type === 'vacation' ? 'Отпуск' : 'Выходной';
                    $group = $type.':'.$employee->id.':'.$source['request_id'];
                    if ($key === $date) {
                        $items[] = ['id' => $group.':'.$source['request_day_id'], 'title' => $employee->name,
                            'type' => $type, 'label' => $label, 'start' => $key, 'end' => $key,
                            'status' => $source['status'], 'description' => $source['reason'], 'priority' => 80,
                            'employee_id' => $employee->id];
                    }
                    if ($source['status'] !== 'approved' || $day['state'] !== 'approved_absence') {
                        continue;
                    }
                    $last = array_key_last($ranges[$group] ?? []);
                    if ($last !== null && CarbonImmutable::parse($ranges[$group][$last]['end'])->addDay()->toDateString() === $key) {
                        $ranges[$group][$last]['end'] = $key;
                    } else {
                        $ranges[$group][] = ['id' => $group.':'.$key, 'title' => $employee->name.' · '.$label,
                            'type' => $type, 'start' => $key, 'end' => $key, 'priority' => 80,
                            'employee_id' => $employee->id];
                    }
                }
            }
            foreach ($ranges as $segments) {
                foreach ($segments as $segment) {
                    $month[] = $segment;
                }
            }
        }
        foreach ($items as &$item) {
            if (isset($item['employee_id']) && $item['status'] === 'approved') {
                foreach ($month as $segment) {
                    if (isset($segment['employee_id']) && $segment['employee_id'] === $item['employee_id']
                        && $segment['type'] === $item['type'] && str_starts_with($item['id'], substr($segment['id'], 0, strrpos($segment['id'], ':')).':')
                        && $date >= $segment['start'] && $date <= $segment['end']) {
                        $item['start'] = $segment['start'];
                        $item['end'] = $segment['end'];
                        break;
                    }
                }
            }
        }
        unset($item);
        $filters = array_values(array_intersect($allowed, ['workflow', 'tasks', 'holiday', 'peak', 'strike', 'finance']));
        if (! $includeTasks) {
            $filters = array_values(array_diff($filters, ['tasks']));
        }
        if (in_array('vacation', $allowed, true)) {
            $filters[] = 'day_off';
            $filters[] = 'vacation';
        }
        return ['events' => collect($items)->sortByDesc('priority')->values()->all(),
            'month_events' => collect($month)->sortByDesc('priority')->values()->all(),
            'regular_days_off' => $regular, 'event_types' => $filters];
    }

    public function setCompletion(User $user, int $taskId, bool $done, CarbonImmutable $now): void
    {
        app(PlannerTaskActions::class)->setCompletion($user, $taskId, $done, $now);
    }
}
