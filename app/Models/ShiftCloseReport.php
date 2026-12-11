<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ShiftCloseReport extends Model
{
    protected $fillable = ['user_id', 'date', 'districts', 'covered_people', 'answers', 'notes', 'submitted_at'];

    protected function casts(): array
    {
        return [
            'date' => 'string',
            'districts' => 'array',
            'covered_people' => 'array',
            'answers' => 'array',
            'notes' => 'array',
            'submitted_at' => 'datetime',
        ];
    }
}
