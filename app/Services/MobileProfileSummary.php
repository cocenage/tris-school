<?php

namespace App\Services;

use App\Models\AntigocciaReport;
use App\Models\Coaching;
use App\Models\ControlResponse;
use App\Models\User;
use App\Services\Learning\LearningCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MobileProfileSummary
{
    public function forEmployee(User $employee): array
    {
        $actor = auth()->user();
        abort_unless($actor?->isApproved(), 403);
        if ($actor->id !== $employee->id) {
            abort_unless(app(StaffDirectory::class)->query($actor)->whereKey($employee->id)->exists(), 403);
        }
        $preview = app(RolePreviewContext::class)->isActive();
        $today = CarbonImmutable::now('Europe/Rome')->startOfDay();
        $monthStart = $today->startOfMonth();
        $from = $monthStart->toDateString();
        $through = $today->toDateString();
        $manager = in_array($employee->role, ['supervisor', 'admin'], true);
        $staff = ! $preview && in_array($employee->role, ['cleaner', 'supervisor', 'admin'], true);
        $tables = Schema::getTableListing(schemaQualified: false);
        $controls = collect();
        $controlCount = null;
        $coachingCount = null;
        $antigocciaCount = null;
        $lastControl = null;
        $checkedEmployees = null;
        $activity = array_fill(0, (int) ceil($today->day / 3), 0);
        $activeDays = null;

        if ($staff && in_array('control_responses', $tables, true)) {
            $dateSql = "COALESCE(NULLIF(CAST(inspection_date AS TEXT), ''), NULLIF(CAST(cleaning_date AS TEXT), ''), NULLIF(CAST(sent_at AS TEXT), ''), CAST(created_at AS TEXT))";
            $date = DB::raw($dateSql);
            $query = ControlResponse::query()->where($manager ? 'supervisor_id' : 'cleaner_id', $employee->id)
                ->where('status', ControlResponse::STATUS_SENT)->whereRaw('SUBSTR('.$dateSql.', 1, 10) >= ?', [$from])
                ->whereRaw('SUBSTR('.$dateSql.', 1, 10) <= ?', [$through]);
            $controlCount = (clone $query)->count();
            if ($manager) {
                $checkedEmployees = (clone $query)->whereNotNull('cleaner_id')->distinct()->count('cleaner_id');
                $daily = (clone $query)->toBase()->reorder()->selectRaw('SUBSTR('.$dateSql.', 1, 10) as activity_date, COUNT(*) as total')
                    ->groupBy('activity_date')->get();
                $activeDays = $daily->count();
                foreach ($daily as $day) {
                    $offset = (int) CarbonImmutable::parse($from, 'Europe/Rome')->diffInDays(CarbonImmutable::parse($day->activity_date, 'Europe/Rome'));
                    if ($offset >= 0 && $offset < $today->day) {
                        $activity[intdiv($offset, 3)] += (int) $day->total;
                    }
                }
            }
            $controls = (clone $query)->orderByDesc($date)->orderByDesc('id')->limit(12)
                ->get(['id', 'result_zone', 'inspection_date', 'cleaning_date', 'sent_at', 'created_at'])->reverse()->values();
            $last = $controls->last();
            $lastControl = $last ? ($last->inspection_date ?? $last->cleaning_date ?? $last->sent_at ?? $last->created_at) : null;
        }
        if ($staff && in_array('coachings', $tables, true)) {
            $dateSql = "COALESCE(NULLIF(CAST(inspection_date AS TEXT), ''), CAST(created_at AS TEXT))";
            $date = DB::raw($dateSql);
            $coachingCount = Coaching::query()->where($manager ? 'supervisor_id' : 'user_id', $employee->id)->where('status', 'sent')
                ->whereRaw('SUBSTR('.$dateSql.', 1, 10) >= ?', [$from])->whereRaw('SUBSTR('.$dateSql.', 1, 10) <= ?', [$through])->count();
        }
        if ($staff && ! $manager && in_array('antigoccia_reports', $tables, true)) {
            // Reports count submissions by this employee, not evaluations of the employee.
            $antigocciaCount = AntigocciaReport::query()->where('user_id', $employee->id)
                ->whereDate(DB::raw('COALESCE(cleaning_date, created_at)'), '>=', $from)
                ->whereDate(DB::raw('COALESCE(cleaning_date, created_at)'), '<=', $through)->count();
        }
        $learning = null;
        if (! $preview && $actor->id === $employee->id
            && ! array_diff(['instructions', 'instruction_categories', 'learning_lesson_progress'], $tables)) {
            $catalog = app(LearningCatalog::class);
            $learning = $catalog->progress($employee, $catalog->lessons($employee)->get());
        }
        return [
            'manager' => $manager,
            'available' => $staff,
            'month_label' => $today->locale('ru')->translatedFormat('F'),
            'date_from' => $from,
            'date_to' => $through,
            'checked_employees' => $checkedEmployees,
            'activity' => $activity,
            'active_days' => $activeDays,
            'status' => $staff ? app(StaffDirectory::class)->todayStatuses([$employee])->get($employee->id, 'unknown') : 'unknown',
            'controls' => $controls,
            'control_count' => $controlCount,
            'coaching_count' => $coachingCount,
            'antigoccia_count' => $antigocciaCount,
            'last_control' => $lastControl,
            'learning' => $learning,
        ];
    }
}
