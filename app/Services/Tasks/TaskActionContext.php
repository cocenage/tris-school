<?php

namespace App\Services\Tasks;

use App\Models\User;
use App\Services\Apartments\ApartmentAccessService;
use App\Services\Pulse\FocusDayService;

final class TaskActionContext
{
    /** Resolve suggestions only from an active task actually assigned to this user. */
    public static function resolve(User $user, mixed $id, string $type): array
    {
        if ($id === null) return [];
        abort_unless(is_scalar($id) && ctype_digit((string) $id) && (int) $id > 0, 404);
        abort_unless($user->is_active && $user->canViewAllStaffActivity(), 403);
        $task = FocusDayService::assigned($user)->notClosed()->where('type', $type)->findOrFail((int) $id);
        $apartment = $task->apartment_id && app(ApartmentAccessService::class)->visibleQuery($user)
            ->where('is_active', true)->whereKey($task->apartment_id)->exists() ? (int) $task->apartment_id : null;
        $subject = $task->subject_employee_id && User::query()->activeStaff()
            ->whereIn('role', $type === 'coaching' ? ['cleaner'] : ['cleaner', 'supervisor'])
            ->whereKey($task->subject_employee_id)->exists() ? (int) $task->subject_employee_id : null;
        return ['apartment_id' => $apartment, 'cleaner_id' => $subject];
    }
}
