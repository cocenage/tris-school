<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TelegramOksShiftChange extends Model
{
    protected $fillable = [
        'shift_district_id', 'event', 'previous_assigned_user_id', 'assigned_user_id',
        'previous_cleanings_count', 'cleanings_count', 'actor_user_id', 'interaction_id',
        'source_telegram_message_id',
    ];

    public function district(): BelongsTo
    {
        return $this->belongsTo(TelegramOksShiftDistrict::class, 'shift_district_id');
    }
}
