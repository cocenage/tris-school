<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApartmentAccessRequest extends Model
{
    protected $fillable = ['apartment_id', 'user_id', 'apartment_name', 'status', 'pending_key', 'comment',
        'admin_comment', 'reviewed_by', 'answered_at', 'answer_seen_at', 'expires_at'];

    protected $casts = ['answered_at' => 'datetime', 'answer_seen_at' => 'datetime', 'expires_at' => 'datetime'];

    public function apartment(): BelongsTo
    {
        return $this->belongsTo(Apartment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
