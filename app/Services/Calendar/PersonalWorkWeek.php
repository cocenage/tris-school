<?php

namespace App\Services\Calendar;

use App\Models\PersonalWorkBlock;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class PersonalWorkWeek
{
    public function save(User $user, array $data, ?int $id = null): PersonalWorkBlock
    {
        return DB::transaction(function () use ($user, $data, $id): PersonalWorkBlock {
            // Serialize changes to one person's week, including simultaneous tabs.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $query = PersonalWorkBlock::query()->where('user_id', $user->id);
            $block = $id ? (clone $query)->findOrFail($id) : new PersonalWorkBlock(['user_id' => $user->id]);
            if ($data['ends_at'] <= $data['starts_at']) {
                throw ValidationException::withMessages(['endsAt' => 'Конец должен быть позже начала.']);
            }
            $overlap = (clone $query)->where('weekday', $data['weekday'])
                ->when($id, fn ($q) => $q->whereKeyNot($id))
                ->where('starts_at', '<', $data['ends_at'])
                ->where('ends_at', '>', $data['starts_at'])->exists();
            if ($overlap) {
                throw ValidationException::withMessages(['startsAt' => 'В этот день время пересекается с другим интервалом.']);
            }
            $block->fill($data)->save();

            return $block;
        });
    }

    public function events(User $user, Carbon $from, Carbon $through): array
    {
        if (! Schema::hasTable('personal_work_blocks')) {
            return [];
        }
        $blocks = PersonalWorkBlock::query()->where('user_id', $user->id)->get()->groupBy('weekday');
        $events = [];
        for ($day = $from->copy()->startOfDay(); $day->lte($through); $day->addDay()) {
            foreach ($blocks->get($day->dayOfWeekIso, []) as $block) {
                $date = $day->toDateString();
                $start = substr($block->starts_at, 0, 5);
                $end = substr($block->ends_at, 0, 5);
                $events[] = [
                    'id' => 'personal-work-'.$block->id.'-'.$date, 'title' => $block->title,
                    'type' => 'personal_work', 'start' => $day->copy(), 'end' => $day->copy(),
                    'priority' => 0, 'description' => $start.'–'.$end,
                    'meta' => ['display_time' => $start.'–'.$end, 'time_start' => $start, 'time_end' => $end],
                ];
            }
        }

        return $events;
    }
}
