<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ControlRecommendationDraft extends Model
{
    protected $fillable = ['control_response_id', 'body'];

    public function response(): BelongsTo
    {
        return $this->belongsTo(ControlResponse::class, 'control_response_id');
    }
}
