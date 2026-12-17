<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeCalendarAttendance extends Model
{
    protected $fillable = [
        'user_id',
        'attendance_date',
        'marked_at',
        'marked_by',
        'marked_by_name_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'attendance_date' => 'date',
            'marked_at' => 'immutable_datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function marker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_by');
    }
}
