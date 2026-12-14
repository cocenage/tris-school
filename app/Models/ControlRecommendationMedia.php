<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ControlRecommendationMedia extends Model
{
    protected $table = 'control_recommendation_media';

    protected $fillable = ['control_response_id', 'path', 'original_name', 'mime', 'size', 'published_at'];

    protected $casts = ['published_at' => 'datetime'];
}
