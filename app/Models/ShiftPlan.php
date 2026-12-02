<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ShiftPlan extends Model
{
    protected $fillable = ['date', 'published_by', 'assignments', 'tasks', 'telegram_text', 'published_at'];

    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'assignments' => 'array',
            'tasks' => 'array',
            'published_at' => 'datetime',
        ];
    }
}
