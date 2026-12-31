<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PersonalWorkBlock extends Model
{
    protected $fillable = ['user_id', 'weekday', 'title', 'starts_at', 'ends_at'];

    protected $casts = ['weekday' => 'integer'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
