<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffFormAttachmentSync extends Model
{
    protected $guarded = ['id'];

    // Eloquent does not hydrate database defaults after firstOrCreate().
    // The initial publish must see the pending state before enqueueing files.
    protected $attributes = [
        'state' => 'pending',
        'card_dirty' => false,
        'attempts' => 0,
    ];

    protected $casts = [
        'card_dirty' => 'boolean',
        'attempts' => 'integer',
        'next_attempt_at' => 'datetime',
    ];
}
