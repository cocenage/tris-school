<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffFormAttachmentSync extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'attempts' => 'integer',
        'next_attempt_at' => 'datetime',
    ];
}
