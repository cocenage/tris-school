<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffFormAttachmentSync extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'card_dirty' => 'boolean',
        'attempts' => 'integer',
        'next_attempt_at' => 'datetime',
    ];
}
