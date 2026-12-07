<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ShiftCloseReport extends Model
{
    protected $fillable = ['user_id', 'date', 'districts', 'answers', 'notes', 'submitted_at'];

    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'districts' => 'array',
            'answers' => 'array',
            'notes' => 'array',
            'submitted_at' => 'datetime',
        ];
    }
}
