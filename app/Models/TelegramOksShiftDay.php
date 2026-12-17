<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TelegramOksShiftDay extends Model
{
    protected $fillable = [
        'work_date', 'chat_id', 'thread_id', 'telegram_message_id', 'delivery_status', 'version',
        'count_input_user_id', 'count_input_district_key',
    ];

    protected $casts = [
        'work_date' => 'date',
        'telegram_message_id' => 'integer',
        'version' => 'integer',
        'count_input_user_id' => 'integer',
    ];

    public function districts(): HasMany
    {
        return $this->hasMany(TelegramOksShiftDistrict::class, 'shift_day_id');
    }
}
