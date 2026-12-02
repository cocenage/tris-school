<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class QualityDepartment
{
    public static function canView(?User $actor): bool
    {
        return $actor?->isApproved() && in_array($actor->role, ['cleaner', 'supervisor', 'admin'], true)
            && ! app(RolePreviewContext::class)->isActive();
    }

    public function query(User $actor): Builder
    {
        abort_unless(self::canView($actor), 403);

        $query = User::query()->activeStaff()->where('role', 'supervisor');
        $columns = ['id', 'name', 'work_started_at', 'telegram_avatar_path', 'telegram_photo_url'];
        if (Schema::hasColumn('users', 'profile_avatar_path')) {
            $columns[] = 'profile_avatar_path';
        }
        if (Schema::hasColumn('users', 'quality_visible')) {
            $query->where('quality_visible', true)->orderBy('quality_sort');
            $columns = array_merge($columns, ['quality_name', 'quality_specialization', 'quality_duties', 'quality_bio', 'quality_phone', 'quality_telegram']);
        }

        return $query->select($columns)->orderBy('name')->orderBy('id');
    }

    public function members(User $actor, ?int $member = null): Collection
    {
        return $this->query($actor)->when($member !== null, fn (Builder $query) => $query->whereKey($member))
            ->get()->map(fn (User $user) => self::card($user));
    }

    /** Explicit allowlist. Never serialize the underlying employee or registration data. */
    public static function card(User $user): array
    {
        $phone = trim((string) $user->quality_phone);
        $dial = preg_replace('/[\s().-]/u', '', $phone);
        if (! preg_match('/^\+?[0-9]{6,15}$/D', $dial)) {
            $phone = '';
            $dial = '';
        }
        $telegram = ltrim(trim((string) $user->quality_telegram), '@');
        if (! preg_match('/^[a-zA-Z][a-zA-Z0-9_]{4,31}$/D', $telegram)) {
            $telegram = '';
        }
        $duties = collect(preg_split('/\R/u', (string) $user->quality_duties) ?: [])
            ->map(fn (string $line) => trim($line))->filter()->unique()->take(12)->values()->all();

        $today = \Carbon\CarbonImmutable::now('Europe/Rome')->startOfDay();
        $started = $user->work_started_at;
        $tenure = $started && $started->toDateString() <= $today->toDateString()
            ? $started->toImmutable()->locale('ru')->diffForHumans($today, ['syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE, 'parts' => 1, 'short' => true])
            : null;

        return [
            'tenure' => $tenure,
            'id' => (int) $user->id,
            'name' => trim((string) $user->quality_name) ?: ($user->name ?: 'Супервайзер'),
            'avatar' => $user->avatar_url,
            'specialization' => trim((string) $user->quality_specialization),
            'since' => $user->work_started_at ? preg_replace('/^\d+\s+/u', '', $user->work_started_at->locale('ru')->isoFormat('D MMMM YYYY')).' года' : null,
            'duties' => $duties,
            'bio' => trim((string) $user->quality_bio),
            'phone' => $phone,
            'phone_url' => $dial !== '' ? 'tel:'.$dial : null,
            'telegram' => $telegram,
            'telegram_url' => $telegram !== '' ? 'https://t.me/'.$telegram : null,
        ];
    }
}
