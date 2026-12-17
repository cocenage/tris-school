<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TelegramOksShiftDistrict extends Model
{
    protected $fillable = ['shift_day_id', 'district_key', 'assigned_user_id', 'cleanings_count'];

    protected $casts = [
        'assigned_user_id' => 'integer',
        'cleanings_count' => 'integer',
    ];

    public function shiftDay(): BelongsTo
    {
        return $this->belongsTo(TelegramOksShiftDay::class, 'shift_day_id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function changes(): HasMany
    {
        return $this->hasMany(TelegramOksShiftChange::class, 'shift_district_id');
    }
}
