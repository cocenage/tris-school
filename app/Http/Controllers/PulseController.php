<?php

namespace App\Http\Controllers;

use App\Services\Pulse\PulseService;
use App\Services\Pulse\FocusDayService;
use App\Services\Tasks\PlannerTaskActions;
use App\Services\Pulse\FocusBirthday;
use Carbon\CarbonImmutable;
use App\Services\RolePreviewContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PulseController extends Controller
{
    public function __invoke(Request $request, PulseService $pulse, RolePreviewContext $preview, FocusDayService $day): JsonResponse
    {
        abort_unless($request->user()?->isApproved(), 403);
        abort_if($preview->isActive(), 403);
        abort_unless(in_array($request->user()->role, ['cleaner', 'supervisor', 'admin'], true), 403);

        $now = CarbonImmutable::now('Europe/Rome');
        if ($request->boolean('focus') && \App\Services\MobilePreview::usesShell($request)) {
            app(\App\Services\Tasks\AcademyOnboardingTask::class)->ensureFor($request->user());
        }
        $snapshot = $pulse->snapshot($request->user(), $now);
        if ($request->boolean('focus') && \App\Services\MobilePreview::usesShell($request)) {
            $snapshot['focus'] = $day->snapshot($request->user(), $now);
            $snapshot['focus']['can_view_team'] = in_array($request->user()->role, ['admin', 'supervisor'], true) && \Illuminate\Support\Facades\Gate::forUser($request->user())->allows('view-employee-calendars');
            $snapshot['focus']['calendar_people'] = $snapshot['focus']['can_view_team']
                ? \App\Models\User::query()->activeStaff()->whereIn('role', ['cleaner', 'supervisor'])
                    ->where('id', '!=', $request->user()->id)->orderBy('name')->orderBy('id')->get()
                    ->map(fn ($person) => ['id' => $person->id, 'name' => $person->name, 'role' => $person->role, 'thumbnail' => $person->avatar_url])->values()->all()
                : [];
            $snapshot['focus']['task_create_url'] = $request->user()->canManageTasks()
                ? route('page-tasks', ['create' => 1], false) : null;
            $snapshot['focus']['employee_calendars_url'] = $snapshot['focus']['can_view_team']
                ? route('page-users', [], false) : null;
            $snapshot['focus']['avatar'] = $request->user()->avatar_url;
            $snapshot['focus']['birthday_key'] = FocusBirthday::key($request->user(), $now);
            $snapshot['focus']['initials'] = mb_strtoupper(mb_substr($request->user()->greetingName(), 0, 1));
            if ($request->filled('planner_date')) {
                $data = $request->validate([
                    'planner_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
                    'scope' => ['nullable', 'in:mine,team,employee'],
                    'employee' => ['nullable', 'integer', 'min:1'],
                    'stats_period' => ['nullable', 'in:month,quarter,year'],
                    'include_team' => ['nullable', 'boolean'],
                ]);
                $selected = CarbonImmutable::parse($data['planner_date'], 'Europe/Rome');
                $scope = $data['scope'] ?? 'mine';
                $employeeId = isset($data['employee']) ? (int) $data['employee'] : null;
                $snapshot['planner'] = $day->planner($request->user(), $now, $selected, $scope, $employeeId);
                // The shared grid can add an authorized team layer without changing
                // the personal planner or duplicating the common work events.
                if ($scope === 'mine' && $request->boolean('include_team') && $snapshot['focus']['can_view_team']) {
                    $snapshot['planner']['team_overlay'] = $day->teamCalendarOverlay($request->user(), $now, $selected);
                }
                $snapshot['planner']['calendar_statistics'] = $day->calendarStatistics(
                    $request->user(), $selected, $scope, $employeeId, $data['stats_period'] ?? 'month'
                );
            }
        }

        // Synthetic atmosphere is a presentation-only DEV fixture, not operational weather.
        if ($request->boolean('focus') && ($demo = \App\Services\Weather\DevAtmosphere::snapshot())) {
            $snapshot['widget_weather_demo'] = $demo;
        }

        if ($request->boolean('widget_status') && $request->user()->isAdmin()) {
            try {
                $snapshot['widget_status'] = app(\App\Services\Telegram\TelegramOperationsStatus::class)->snapshot($now);
            } catch (\Throwable $error) {
                report($error);
                $snapshot['widget_status'] = null;
            }
        }

        return response()->json($snapshot)
            ->header('Cache-Control', 'private, no-store');
    }
    public function changeDay(Request $request, int $employee, RolePreviewContext $preview, \App\Services\Calendar\EmployeeWorkCalendarManagementService $management): JsonResponse
    {
        abort_unless(\App\Services\MobilePreview::usesShell($request), 403);
        $preview->assertWritable();
        \Illuminate\Support\Facades\Gate::authorize('view-employee-calendars');
        $person = \App\Models\User::query()->activeStaff()->whereIn('role', ['cleaner', 'supervisor'])->findOrFail($employee);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:2100-12-31'],
            'state' => ['required', 'in:planned_work,regular_day_off,approved_absence'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $management->changeOperationalDay($person, $data['date'], $data['state'], $request->user(), $data['reason']);
        return response()->json(['ok' => true])->header('Cache-Control', 'private, no-store');
    }

    public function skipDailyForm(Request $request, RolePreviewContext $preview, PlannerTaskActions $actions): JsonResponse
    {
        abort_unless(\App\Services\MobilePreview::usesShell($request), 403);
        $preview->assertWritable();
        abort_unless(in_array($request->user()->role, ['supervisor', 'admin'], true), 403);
        $data = $request->validate([
            'kind' => ['required', 'in:shift_plan,shift_close'],
            'date' => ['required', 'date_format:Y-m-d'],
            'skip' => ['required', 'boolean'],
        ]);
        $actions->skipDailyForm($request->user(), $data['kind'], $data['date'], (bool) $data['skip'], CarbonImmutable::now('Europe/Rome'));

        return response()->json(['ok' => true])->header('Cache-Control', 'private, no-store');
    }

    public function subtask(Request $request, int $task, int $item, RolePreviewContext $preview, PlannerTaskActions $actions): JsonResponse
    {
        abort_unless(\App\Services\MobilePreview::usesShell($request), 403);
        $preview->assertWritable();
        abort_unless(in_array($request->user()->role, ['cleaner', 'supervisor', 'admin'], true), 403);
        $data = $request->validate(['done' => ['required', 'boolean']]);
        $actions->setSubtaskCompletion($request->user(), $task, $item, (bool) $data['done'], CarbonImmutable::now('Europe/Rome'));

        return response()->json(['ok' => true])->header('Cache-Control', 'private, no-store');
    }

    public function quickTask(Request $request, RolePreviewContext $preview): JsonResponse
    {
        abort_unless(\App\Services\MobilePreview::usesShell($request), 403);
        $preview->assertWritable();
        $user = $request->user();
        abort_unless(in_array($user->role, ['cleaner', 'supervisor', 'admin'], true), 403);
        $data = $request->validate(['title' => ['required', 'string', 'max:255']]);
        $title = trim($data['title']);
        abort_if($title === '', 422);
        $task = \App\Models\Task::create([
            'title' => $title,
            'created_by' => $user->id,
            'assigned_to' => $user->id,
            'status' => 'new',
            'priority' => 'normal',
            'starts_at' => CarbonImmutable::now('Europe/Rome'),
        ]);

        return response()->json(['ok' => true, 'id' => $task->id], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function complete(Request $request, int $task, RolePreviewContext $preview, PlannerTaskActions $actions): JsonResponse
    {
        abort_unless(\App\Services\MobilePreview::usesShell($request), 403);
        $preview->assertWritable();
        abort_unless(in_array($request->user()->role, ['cleaner', 'supervisor', 'admin'], true), 403);
        $data = $request->validate(['done' => ['required', 'boolean']]);
        $actions->setCompletion($request->user(), $task, (bool) $data['done'], CarbonImmutable::now('Europe/Rome'));

        return response()->json(['ok' => true])->header('Cache-Control', 'private, no-store');
    }
}
