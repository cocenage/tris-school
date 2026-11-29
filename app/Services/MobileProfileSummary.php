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
        $from = $today->subDays(29)->toDateString();
        $through = $today->toDateString();
        $staff = ! $preview && in_array($employee->role, ['cleaner', 'supervisor'], true);
        $tables = Schema::getTableListing(schemaQualified: false);
        $controls = collect();
        $controlCount = null;
        $coachingCount = null;
        $antigocciaCount = null;
        $lastControl = null;

        if ($staff && in_array('control_responses', $tables, true)) {
            $date = DB::raw('COALESCE(inspection_date, cleaning_date, sent_at, created_at)');
            $query = ControlResponse::query()->where('cleaner_id', $employee->id)
                ->where('status', ControlResponse::STATUS_SENT)->whereDate($date, '>=', $from)
                ->whereDate($date, '<=', $through);
            $controlCount = (clone $query)->count();
            $controls = (clone $query)->orderByDesc($date)->orderByDesc('id')->limit(12)
                ->get(['id', 'result_zone', 'inspection_date', 'cleaning_date', 'sent_at', 'created_at'])->reverse()->values();
            $last = $controls->last();
            $lastControl = $last ? ($last->inspection_date ?? $last->cleaning_date ?? $last->sent_at ?? $last->created_at) : null;
        }
        if ($staff && in_array('coachings', $tables, true)) {
            $date = DB::raw('COALESCE(inspection_date, sent_at, created_at)');
            $coachingCount = Coaching::query()->where('user_id', $employee->id)->where('status', 'sent')
                ->whereDate($date, '>=', $from)->whereDate($date, '<=', $through)->count();
        }
        if ($staff && in_array('antigoccia_reports', $tables, true)) {
            // Reports count submissions by this employee, not evaluations of the employee.
            $antigocciaCount = AntigocciaReport::query()->where('user_id', $employee->id)
                ->whereDate('cleaning_date', '>=', $from)->whereDate('cleaning_date', '<=', $through)->count();
        }
        $learning = null;
        if (! $preview && $actor->id === $employee->id
            && ! array_diff(['instructions', 'instruction_categories', 'learning_lesson_progress'], $tables)) {
            $catalog = app(LearningCatalog::class);
            $learning = $catalog->progress($employee, $catalog->lessons($employee)->get());
        }
        return [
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
