<?php

namespace App\Services\Apartments;

use App\Models\Apartment;
use App\Models\ApartmentUserAccess;
use App\Models\User;
use App\Models\Task;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class ApartmentAccessService
{
    public function visibleQuery(?User $user): Builder
    {
        if (! $user) {
            return Apartment::query()->whereKey(0);
        }

        if ($user->isAdmin() || ($user->isApproved() && $user->hasPanelAccess('admin'))) {
            return Apartment::query();
        }

        // A scheduled cleaning grants access only for its local calendar day.
        // Never create a persistent grant: cancellation, reassignment and expiry
        // must immediately change the authorization result.
        $cleaning = $this->cleaningApartmentsToday($user);

        return Apartment::query()
            ->where('is_active', true)
            ->where('information_status', 'published')
            ->where(function (Builder $access) use ($user, $cleaning): void {
                $access->whereHas('accessGrants', fn (Builder $grants): Builder => $grants
                    ->where('user_id', $user->id)
                    ->active());
                if ($cleaning !== null) {
                    $access->orWhereIn('apartments.id', $cleaning);
                }
            });
    }

    private function cleaningApartmentsToday(User $user): ?Builder
    {
        if ($user->role !== 'cleaner' || ! $user->isApproved() || ! $user->is_active
            || ! Schema::hasColumns('tasks', ['type', 'apartment_id', 'assigned_to', 'status', 'starts_at', 'deadline_at'])) {
            return null;
        }

        $start = now('Europe/Rome')->startOfDay();
        $end = $start->copy()->addDay();
        $hasAssignees = Schema::hasTable('task_assignees');

        return Task::query()->select('apartment_id')
            ->whereNotNull('apartment_id')
            ->where('type', 'cleaning')
            ->where('status', '!=', 'cancelled')
            ->where(function (Builder $assigned) use ($user, $hasAssignees): void {
                $assigned->where('assigned_to', $user->id);
                if ($hasAssignees) {
                    $assigned->orWhereHas('assignees', fn (Builder $people) => $people->where('users.id', $user->id));
                }
            })
            ->where(function (Builder $day) use ($start, $end): void {
                $day->where(fn (Builder $scheduled) => $scheduled->where('starts_at', '>=', $start)->where('starts_at', '<', $end))
                    ->orWhere(fn (Builder $deadline) => $deadline->whereNull('starts_at')
                        ->where('deadline_at', '>=', $start)->where('deadline_at', '<', $end));
            });
    }

    public function canView(?User $user, Apartment $apartment): bool
    {
        return $this->visibleQuery($user)->whereKey($apartment->getKey())->exists();
    }

    public function canManage(?User $user): bool
    {
        return (bool) $user && $user->isApproved() && ($user->isAdmin() || $user->hasPanelAccess('admin'));
    }

    public function canViewDrafts(?User $user): bool
    {
        return $this->canManage($user);
    }

    public function grant(User $actor, Apartment $apartment, User|int $user, DateTimeInterface|string|null $expiresAt = null): ApartmentUserAccess
    {
        $this->authorizeManage($actor);

        $granteeId = $user instanceof User ? $user->getKey() : $user;
        $expires = $expiresAt instanceof DateTimeInterface
            ? Carbon::instance($expiresAt)
            : ($expiresAt ? Carbon::parse($expiresAt, config('app.timezone', 'Europe/Rome')) : null);

        return ApartmentUserAccess::updateOrCreate(
            ['apartment_id' => $apartment->getKey(), 'user_id' => $granteeId],
            ['granted_by' => $actor->getKey(), 'expires_at' => $expires],
        );
    }

    public function revoke(User $actor, ApartmentUserAccess $grant): void
    {
        $this->authorizeManage($actor);
        $grant->delete();
    }

    private function authorizeManage(User $actor): void
    {
        if (! $this->canManage($actor)) {
            throw new AuthorizationException('У пользователя нет права управлять доступом к квартирам.');
        }
    }
}
