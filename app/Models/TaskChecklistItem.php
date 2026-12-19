<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskChecklistItem extends Model
{
    protected $fillable = [
        'task_id',
        'title',
        'deadline_at',
        'is_done',
        'done_by',
        'done_at',
        'sort_order',
    ];

    protected $casts = [
        'is_done' => 'boolean',
        'deadline_at' => 'datetime',
        'done_at' => 'datetime',
    ];

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function doneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    public function moveBy(int $direction): void
    {
        $this->getConnection()->transaction(function () use ($direction): void {
            $items = $this->task()->lockForUpdate()->firstOrFail()
                ->checklistItems()->orderBy('id')->lockForUpdate()->get()->all();
            $index = array_search($this->id, array_column($items, 'id'), true);
            if ($index === false || ! in_array($direction, [-1, 1], true) || ! isset($items[$index + $direction])) {
                return;
            }

            $other = $index + $direction;
            [$items[$index], $items[$other]] = [$items[$other], $items[$index]];
            foreach ($items as $position => $item) {
                $item->sort_order = ($position + 1) * 10;
                if ($item->isDirty('sort_order')) {
                    $item->save();
                }
            }
        });
    }

    public function toggleDone(int $userId): void
    {
        $nextState = ! $this->is_done;

        $this->update([
            'is_done' => $nextState,
            'done_by' => $nextState ? $userId : null,
            'done_at' => $nextState ? now() : null,
        ]);
    }
}
