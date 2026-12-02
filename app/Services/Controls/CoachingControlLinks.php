<?php

namespace App\Services\Controls;

use App\Models\Coaching;
use App\Models\ControlResponse;
use App\Models\User;
use App\Services\RolePreviewContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class CoachingControlLinks
{
    /** @return list<int> */
    public static function ids(?string $value): array
    {
        if (blank($value)) {
            return [];
        }

        $decoded = json_decode($value, true);
        $values = is_array($decoded) && array_is_list($decoded) ? $decoded : (preg_match('/^\d+(?:\s*,\s*\d+)*$/D', trim($value)) ? explode(',', trim($value)) : []);

        return collect($values)->filter(fn ($id) => (is_int($id) || is_string($id)) && filter_var(trim((string) $id), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false)
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public function canCreateFrom(?User $actor, ControlResponse $control): bool
    {
        return $actor?->canViewAllStaffActivity()
            && ! app(RolePreviewContext::class)->isActive()
            && $control->status === ControlResponse::STATUS_SENT
            && $control->cleaner?->isApproved()
            && $control->cleaner->role === 'cleaner';
    }

    public function forControl(ControlResponse $control, ?User $actor): Collection
    {
        if (! $actor?->isApproved()
            || (! $actor->canViewAllStaffActivity() && (int) $control->cleaner_id !== (int) $actor->id)
            || ! Schema::hasColumn('coachings', 'control_response_ids')) {
            return collect();
        }

        return Coaching::query()->where('user_id', $control->cleaner_id)
            ->where('status', 'sent')->whereNotNull('control_response_ids')
            ->with('supervisor')->orderByDesc('inspection_date')->orderByDesc('id')->get()
            ->filter(fn (Coaching $coaching) => in_array((int) $control->id, self::ids($coaching->control_response_ids), true))
            ->values();
    }

    public function forCoaching(Coaching $coaching, ?User $actor): Collection
    {
        $ids = self::ids($coaching->control_response_ids);
        if ($ids === [] || ! $actor?->isApproved()
            || (! $actor->canViewAllStaffActivity() && (int) $coaching->user_id !== (int) $actor->id)) {
            return collect();
        }

        return ControlResponse::query()->whereKey($ids)
            ->where('cleaner_id', $coaching->user_id)
            ->where('status', ControlResponse::STATUS_SENT)
            ->with('apartment')->orderByDesc('inspection_date')->orderByDesc('id')->get();
    }
}
